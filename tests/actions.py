"""Integration checks with a real PHP server and a separate demo cookie per buyer."""
import sys
import json
import unittest
from urllib.error import HTTPError
from urllib.parse import urlparse
from urllib.request import build_opener, HTTPCookieProcessor, Request, ProxyHandler

ROOT = sys.argv.pop(1) if len(sys.argv) > 1 else 'http://127.0.0.1:8763/'
if urlparse(ROOT).hostname not in {'localhost', '127.0.0.1', '::1'}:
    raise SystemExit('Use a local copy for the write tests.')


class Buyer:
    def __init__(self):
        self.open = build_opener(ProxyHandler({}), HTTPCookieProcessor()).open
        self.open(ROOT).read()

    def api(self, data=None, query='', expected=200, headers=True):
        args = {'Content-Type': 'application/json'}
        if headers:
            args['X-Portal-Action'] = '1'
        req = Request(ROOT+'api.php'+query, headers=args,
                      data=None if data is None else json.dumps(data).encode())
        try:
            response = self.open(req, timeout=8)
        except HTTPError as exc:
            response = exc
        body = response.read()
        if response.code != expected:
            raise AssertionError((response.code, expected, body[:220]))
        return json.loads(body)


class Actions(unittest.TestCase):
    def setUp(self):
        self.buyer = Buyer()

    def test_quantity_needs_reconfirmation(self):
        new = self.buyer.api({'action':'edit', 'revision':0, 'changes':[{'id':1, 'quantity':10}]})
        self.assertEqual(self.buyer.api(), new)
        self.assertEqual(new['items'][0]['quantity'], 10)
        self.assertEqual(new['items'][0]['status'], 'review')
        self.assertIsNone(new['items'][0]['unitPriceKopecks'])
        self.assertIsNone(new['items'][0]['shippingEta'])
        self.assertEqual(new['items'][1]['status'], 'matched')
        self.assertEqual(new['processedCount'], 8)
        self.assertEqual(new['totalKopecks'], 11548200)
        self.assertIsNone(new['invoice'])
        self.assertEqual(new['previousInvoice']['number'], 'DEMO-853933')
        self.assertEqual(new['revision'], 1)
        self.assertEqual(new['events'][0]['changes'][0]['before'], 8)
        with self.assertRaises(HTTPError) as error:
            self.buyer.open(ROOT+'invoice.php')
        self.assertEqual(error.exception.code, 410)
        error.exception.close()
        self.assertEqual(Buyer().api()['invoice']['amount'], 13178600)

    def check_pdf(self, query='', original=None, status=200):
        if status != 200:
            with self.assertRaises(HTTPError) as error:
                self.buyer.open(ROOT+'invoice.php'+query, timeout=8)
            self.assertEqual(error.exception.code, status)
            error.exception.close()
            return
        with self.buyer.open(ROOT+'invoice.php'+query, timeout=8) as response:
            self.assertEqual(response.headers.get_content_type(), 'application/pdf')
            pdf = response.read()
        self.assertTrue(pdf.startswith(b'%PDF-'))
        if original is not None:
            self.assertEqual(pdf, original)
        return pdf

    def test_return_to_original_quantity(self):
        api = self.buyer.api
        before = api()
        self.assertEqual(before['items'][1]['quantity'], 32)
        pdf = self.check_pdf()
        def second(rev, qty):
            return api({'action':'edit', 'revision':rev, 'changes':[{'id':2,'quantity':qty}]})
        self.assertEqual(second(0, 31)['items'][1]['status'], 'review')
        self.check_pdf(status=410)
        restored = second(1, 32)
        self.assertEqual(restored['items'][1]['status'], 'matched')
        for field in ('invoice', 'items', 'processedCount', 'totalKopecks', 'state', 'previousInvoice'):
            self.assertEqual(restored[field], before[field], field)
        self.assertEqual(len(restored['events']), 2)
        self.assertEqual(api(), restored)
        self.check_pdf(original=pdf)
        undone = api({'action':'undo','revision':2})
        self.assertEqual(undone['state'], 'reissue')
        self.assertEqual(undone['items'][1]['quantity'], 31)
        self.check_pdf(status=410)
        self.assertEqual(second(3, 29)['items'][1]['status'], 'review')
        self.assertEqual(second(4, 31)['items'][1]['status'], 'review')
        self.assertEqual(second(5, 32)['items'], before['items'])
        self.check_pdf(original=pdf)
        cancelled = api({'action':'cancel','revision':6,'reason':'time'})
        self.assertEqual(cancelled['state'], 'cancelled')
        self.check_pdf(status=410)

    def test_restore_one_line_while_another_is_changed(self):
        api = self.buyer.api
        before = api()
        def edit(rev, *lines):
            return api({'action':'edit','revision':rev,'changes':list(lines)})
        edit(0, {'id':1,'quantity':10}, {'id':2,'quantity':31})
        one = edit(1, {'id':1,'quantity':8}, {'name':'Муфта 160 мм','quantity':3})
        self.assertEqual(one['items'][0]['status'], 'matched')
        self.assertEqual(one['items'][0]['unitPriceKopecks'], 203800)
        self.assertEqual(one['items'][0]['shippingEta'], before['items'][0]['shippingEta'])
        self.assertNotIn('previousQuantity', one['items'][0])
        self.assertEqual(one['items'][1]['status'], 'review')
        self.assertEqual(one['processedCount'], 8)
        self.assertEqual(one['state'], 'reissue')
        self.assertFalse(any(i['inInvoice'] for i in one['items']))
        self.check_pdf(status=410)
        both = edit(2, {'id':2,'quantity':32}, {'id':10,'quantity':5})
        self.assertEqual(both['items'][:9], before['items'][:9])
        self.assertEqual(both['items'][-1]['status'], 'pending')
        self.assertEqual(both['totalCount'], 11)
        self.assertEqual(both['totalKopecks'], 13178600)
        self.assertEqual(both['invoice'], before['invoice'])
        self.assertEqual(both['state'], 'partial_invoice')
        self.check_pdf()
        pending = edit(3, {'id':10,'quantity':4})
        self.assertEqual(pending['items'][9], before['items'][9])
        removed = before['items'][2]
        edit(4, {'id':1,'quantity':9}, {'id':3,'remove':True})
        copy = edit(5, {'id':1,'quantity':8}, {'name':removed['clientName'],'quantity':removed['quantity']})
        self.assertEqual(copy['items'][0]['status'], 'matched')
        self.assertEqual(copy['items'][-1]['status'], 'pending')
        self.assertEqual(copy['state'], 'reissue')
        self.check_pdf(status=410)

    def test_restore_matched_product_before_invoice(self):
        q = '?stage=matching'
        before = self.buyer.api(query=q)
        item = next(i for i in before['items'] if i['status']=='matched')
        for revision, qty in enumerate([item['quantity']+1, item['quantity']]):
            after = self.buyer.api({'action':'edit','revision':revision,
                                    'changes':[{'id':item['id'],'quantity':qty}]}, q)
        self.assertEqual(after['processedCount'], before['processedCount'])
        self.assertEqual(after['items'], before['items'])
        self.assertEqual(after['state'], 'matching')
        self.check_pdf(q, status=404)

    def test_original_pdf_for_partial_full_and_withdrawn_returns(self):
        for query in ('?order=852617','?order=848235','?stage=delivered'):
            with self.subTest(order=query):
                original = self.buyer.api(query=query)
                pdf = self.check_pdf(query)
                lines = [{'id':i['id'],'quantity':i['returnable']} for i in original['items'] if i['returnable']]
                self.assertGreater(len(lines), 1)
                def claim(rev, batch, code=200):
                    return self.buyer.api({'action':'return','revision':rev,'lines':batch},query,code)
                first = claim(0, lines[:1])
                self.assertTrue(first['canReturn'])
                self.assertEqual(first['invoice'], original['invoice'])
                self.check_pdf(query, pdf)
                claim(1, lines[:1], 422)
                full = claim(1, lines[1:])
                self.assertFalse(full['canReturn'])
                self.assertEqual(full['returnTotalKopecks'], original['invoice']['amount'])
                self.assertEqual(full['invoice'], original['invoice'])
                self.check_pdf(query, pdf)
                claim(2, lines, 422)
                for revision in (2,3):
                    undo = self.buyer.api({'action':'undo','revision':revision},query)
                    self.assertTrue(undo['canReturn'])
                    self.assertEqual(undo['invoice'], original['invoice'])
                    self.check_pdf(query, pdf)
                self.assertFalse(undo['returns'])

    def test_edit_list(self):
        def edit(*batch, rev=0, status=200, stage=''):
            return self.buyer.api({'action':'edit','revision':rev,'changes':list(batch)}, stage, status)
        first = edit({'name':'Муфта 160 мм', 'unit':'шт.', 'quantity':2, 'price':1},
                     {'id':10, 'quantity':6})
        self.assertEqual(first['invoice']['amount'], 13178600)
        self.assertEqual(first['items'][-1]['status'], 'pending')
        self.assertIsNone(first['items'][-1]['unitPriceKopecks'])
        self.assertEqual(first['totalCount'], 11)
        self.assertEqual(first['state'], 'partial_invoice')
        edit({'id':1,'remove':True}, status=409)
        edit({'id':1,'remove':True}, status=422, stage='?stage=packing')
        edit({'id':1,'quantity':0}, rev=1, status=422)
        edit({'id':1,'quantity':1.2}, rev=1, status=422)
        edit({'id':99,'quantity':1}, rev=1, status=422)
        edit({'name':'  ','quantity':1,'unit':'шт.'}, rev=1, status=422)
        edit(*[{'id':i,'remove':True} for i in range(1,12)], rev=1, status=422)
        full = edit({'id':10,'remove':True},{'id':11,'remove':True},rev=1)
        self.assertEqual(full['state'], 'issued')
        self.assertEqual(full['invoice']['amount'], 13178600)
        third = edit({'id':1,'remove':True},{'name':'Отвод', 'quantity':1, 'unit':'шт.'},rev=2)
        self.assertIsNone(third['invoice'])
        self.assertEqual(third['totalKopecks'], 11548200)
        self.assertEqual(third['state'], 'reissue')
        self.assertEqual(third['items'][-1]['id'], 12)
        self.assertEqual(third['items'][0]['id'], 2)
        self.assertEqual(third['events'][2]['changes'][0]['before'], 8)
        self.assertEqual(self.buyer.api(query='?stage=matching')['revision'],0)

    def test_cancel_and_history(self):
        api = self.buyer.api
        api({'action':'cancel','revision':0},expected=422)
        api({'action':'cancel','revision':0,'reason':'other','comment':'   '},expected=422)
        api({'action':'cancel','revision':0,'reason':'price'},headers=False,expected=403)
        cancelled = api({'action':'cancel','revision':0,'reason':'other','comment':'Купили на месте'})
        self.assertEqual(cancelled, api())
        self.assertEqual(cancelled['state'],'cancelled')
        self.assertEqual(cancelled['cancellation']['comment'],'Купили на месте')
        self.assertTrue(cancelled['cancellation']['at'])
        self.assertFalse(cancelled['canEdit'])
        self.assertIsNone(cancelled['invoice'])
        api({'action':'cancel','revision':1,'reason':'price'}, expected=422)
        api({'action':'edit','revision':1,'changes':[{'id':2,'remove':True}]}, expected=422)
        paid = api({'action':'cancel','revision':0,'reason':'price'},'?stage=packing')
        self.assertEqual(paid['state'],'cancel_requested')
        self.assertEqual(paid['invoice']['payment'],'paid')
        api({'action':'cancel','revision':0,'reason':'price'},'?stage=delivered',422)

    def test_undo_in_sequence_and_reset(self):
        api = self.buyer.api
        api({'action':'edit','revision':0,'changes':[{'id':2,'remove':True}]})
        api({'action':'edit','revision':1,'changes':[{'name':'Уголок','quantity':3}]})
        closed = api({'action':'cancel','revision':2,'reason':'time'})
        self.assertEqual(closed['undo']['kind'],'cancel')
        active = api({'action':'undo','revision':3})
        self.assertIsNone(active['cancellation'])
        self.assertEqual(active['state'],'reissue')
        self.assertEqual(active['events'][2]['reason'],'Не подходят сроки')
        self.assertEqual(active['events'][3]['target'],3)
        fewer = api({'action':'undo','revision':4})
        self.assertEqual(fewer['totalCount'],9)
        self.assertIsNone(fewer['invoice'])
        original = api({'action':'undo','revision':5})
        self.assertEqual(original['invoice']['amount'],13178600)
        self.assertEqual(original['totalCount'],10)
        self.assertIsNone(original['undo'])
        self.assertEqual(len(original['events']),6)
        self.assertEqual(self.buyer.open(ROOT+'invoice.php').read()[:5], b'%PDF-')
        api({'action':'undo','revision':6},expected=422)
        cleared = api({'action':'reset','revision':6})
        self.assertFalse(cleared['events'])
        self.assertEqual(cleared['revision'],7)
        self.assertEqual(api(), cleared)
        api({'action':'cancel','revision':0,'reason':'time'}, expected=409)

    def test_return_quantities_and_withdrawal(self):
        api = self.buyer.api
        archive = '?order=852617'
        def claim(lines, rev=0, query=archive, status=200):
            return api({'action':'return','revision':rev, 'lines':lines, 'comment':'Повреждена упаковка'},query,status)
        items = [{'id':1,'quantity':2,'unitPriceKopecks':1,'lineTotalKopecks':2},{'id':2,'quantity':6}]
        claim([],status=422)
        claim(items,query='',status=422)
        claim(items,query='?stage=shipped',status=422)
        claim([{'id':10,'quantity':1}],query='?stage=delivered',status=422)
        claim([{'id':1,'quantity':13}],status=422)
        claim([items[0],items[0]],status=422)
        first = claim(items)
        self.assertEqual(first['returnTotalKopecks'],653600)
        self.assertEqual(first['returns'][0]['totalKopecks'],653600)
        self.assertEqual(first['returns'][0]['lines'][0]['unitPriceKopecks'],203800)
        self.assertEqual(first['returns'][0]['lines'][0]['lineTotalKopecks'],407600)
        self.assertEqual(first['returns'][0]['lines'][1]['lineTotalKopecks'],246000)
        self.assertEqual(first['invoice']['amount'],3401600)
        self.assertEqual(first['invoice']['payment'],'paid')
        self.assertEqual(first['returns'][0]['comment'],'Повреждена упаковка')
        self.assertIn('852617',first['returns'][0]['number'])
        self.assertEqual(first['items'][0]['returnable'],10)
        self.assertEqual(first['items'][1]['returnable'],0)
        self.assertEqual(first['returns'][0]['lines'][1]['name'],'Отвод DN110 45°')
        claim([{'id':1,'quantity':11}],1,status=422)
        second = claim([{'id':1,'quantity':10}],1)
        self.assertEqual(second['items'][0]['returnable'],0)
        self.assertEqual(len(second['returns']),2)
        self.assertEqual(second['returnTotalKopecks'],2691600)
        undo = api({'action':'undo','revision':2},archive)
        self.assertEqual(undo['items'][0]['returnable'],10)
        self.assertEqual(undo['returnTotalKopecks'],653600)
        self.assertEqual(len(api(query=archive)['returns']),1)
        self.assertFalse(api(query='?order=848235')['returns'])
        self.assertFalse(Buyer().api(query=archive)['returns'])
        self.assertFalse(api()['returns'])
        self.assertEqual(claim([items[0]],query='?stage=delivered')['items'][0]['returnable'],6)

    def test_paid_order_links_one_separate_request(self):
        api = self.buyer.api
        continuation = '?order=853933-1'
        before = api()
        self.assertEqual(len(before['items']),10)
        self.assertFalse(before.get('transfer'))
        for stage in ['packing','partial','shipped','delivered']:
            paid = api(query='?stage='+stage)
            self.assertEqual([x['id'] for x in paid['items']],list(range(1,10)))
            self.assertEqual(paid['invoice']['amount'],13178600)
            self.assertEqual(paid['transfer']['number'],'853933-1')
            self.assertEqual(paid['transfer']['items'],[before['items'][-1]])
        follow = api(query=continuation)
        self.assertTrue(follow['canEdit'] and follow['canCancel'])
        self.assertFalse(follow['canReturn'])
        self.assertEqual(follow['totalCount'],1)
        self.assertEqual(follow['items'][0]['quantity'],4)
        self.assertIsNone(follow['invoice'])
        api(query=continuation+'&stage=issued',expected=404)
        api(query='?order=853933-2',expected=404)
        with self.assertRaises(HTTPError) as error:
            self.buyer.open(ROOT+'invoice.php'+continuation)
        self.assertEqual(error.exception.code,404)
        error.exception.close()
        edit = api({'action':'edit','revision':0,'changes':[{'id':10,'quantity':2}]},continuation)
        self.assertEqual(edit['items'][0]['quantity'],2)
        cancelled = api({'action':'cancel','revision':1,'reason':'time'},continuation)
        self.assertEqual(cancelled['state'],'cancelled')
        self.assertEqual(api(query='?stage=delivered'),paid)
        self.assertEqual(api(),before)
        self.assertEqual(Buyer().api(query=continuation),follow)
        self.assertEqual(api({'action':'undo','revision':2},continuation)['state'],'matching')

    def test_transfer_follows_only_unbilled_changes(self):
        api = self.buyer.api
        add = {'name':'Муфта 160 мм','unit':'шт.','quantity':3}
        original = api({'action':'edit','revision':0,'changes':[{'id':10,'quantity':7},add]})
        paid = api(query='?stage=packing')
        self.assertEqual(paid['invoice']['amount'],13178600)
        self.assertEqual(paid['transfer']['items'],original['items'][9:])
        follow = '?order=853933-1'
        other = api(query=follow)
        self.assertEqual([i['quantity'] for i in other['items']],[7,3])
        edit = {'action':'edit','revision':0,'changes':[{'id':11,'quantity':5}]}
        api(edit,follow,409)
        edit['sourceRevision'] = other['sourceRevision']
        self.assertEqual(api(edit,follow)['items'][1]['quantity'],5)
        api({'action':'edit','revision':1,'changes':[{'id':10,'remove':True},{'id':11,'remove':True}]})
        self.assertIsNone(api(query='?stage=delivered')['transfer'])
        api(query=follow,expected=404)
        api({'action':'undo','revision':2})
        self.assertEqual(api(query=follow)['items'][1]['quantity'],5)

    def test_repeat_is_private_and_editable(self):
        api = self.buyer.api
        source = '?order=852617'
        received = api(query=source)
        form = {'action':'repeat','revision':0,'requestId':'order-repeat-00000001','changes':[
            {'id':1,'quantity':3,'price':1}, {'id':2,'remove':True},
            {'name':'Новая позиция','quantity':2,'unit':'уп.'}]}
        api(form,'',422)
        api(form,'?stage=shipped',422)
        api(dict(form,changes=[{'id':i,'remove':True} for i in range(1,5)]),source,422)
        original = self.buyer.open(ROOT+'invoice.php'+source).read()
        created = api(form,source)
        repeat = '?order='+created['number']
        self.assertEqual(created,api(query=repeat))
        self.assertEqual(api(form,source),created)
        self.assertEqual(created['repeatedFrom'],'852617')
        self.assertEqual(created['stage'],'received')
        self.assertEqual(created['totalCount'],4)
        self.assertEqual(created['processedCount'],0)
        self.assertEqual(created['items'][0]['clientName'],received['items'][0]['invoiceLine']['supplierName'])
        self.assertEqual(created['items'][0]['quantity'],3)
        self.assertEqual(created['items'][-1]['unit'],'уп.')
        self.assertFalse(any(i['inInvoice'] or i['unitPriceKopecks'] for i in created['items']))
        self.assertTrue(created['canEdit'] and created['canCancel'])
        self.assertIsNone(created['invoice'])
        self.assertEqual(api(query=source),received)
        self.assertEqual(original,self.buyer.open(ROOT+'invoice.php'+source).read())
        Buyer().api(query=repeat,expected=404)
        api(query=repeat+'&stage=delivered',expected=404)
        self.assertEqual(api({'action':'edit','revision':0,'changes':[{'id':1,'quantity':6}]},repeat)['items'][0]['quantity'],6)
        self.assertEqual(api({'action':'cancel','revision':1,'reason':'time'},repeat)['state'],'cancelled')
        self.assertEqual(api({'action':'undo','revision':2},repeat)['state'],'received')
        unchanged = api(dict(form,requestId='order-repeat-00000002',changes=[]),'?stage=delivered')
        self.assertNotEqual(unchanged['number'],created['number'])
        self.assertEqual(len(unchanged['items']),9)
        self.assertEqual(unchanged['repeatedFrom'],'853933')

    def test_manager_inbox(self):
        api = self.buyer.api
        for incorrect in (' ', 'x'*1001, {}, None):
            api({'action':'message','revision':0,'text':incorrect},expected=422)
        message = 'Подойдёт ли DN110?'
        sent = api({'action':'message','revision':0,'text':message})
        self.assertEqual(api()['events'][0]['text'], message)
        self.assertEqual(sent['events'][0]['kind'], 'message')
        self.assertIsNone(sent['undo'])
        self.assertEqual(sent['invoice']['amount'],13178600)
        self.assertFalse(Buyer().api()['events'])
        self.assertFalse(api(query='?order=852617')['events'])
        api({'action':'edit','revision':1,'changes':[{'id':1,'quantity':6}]})
        api({'action':'message','revision':2,'text':'Нужен новый счёт'})
        undone = api({'action':'undo','revision':3})
        self.assertEqual(undone['invoice']['amount'],13178600)
        self.assertEqual(undone['events'][2]['kind'], 'message')


if __name__ == "__main__":
    unittest.main()
