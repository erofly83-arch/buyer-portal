<?php
declare(strict_types=1);

namespace Portal;

use PDO;
use RuntimeException;

final class Order
{
    public const STAGES = [
        'received'=>'Заявка принята', 'matching'=>'Подбор', 'issued'=>'Счёт готов',
        'packing'=>'Комплектация', 'partial'=>'Частично отгружено', 'shipped'=>'Отгружено по счёту',
        'delivered'=>'Товар получен',
    ];
    public const ORDER_NO = '853933';
    public const FOLLOW_UP = self::ORDER_NO.'-1';

    // The source data has no timestamps. Only the demo timeline uses these examples.
    private const DEMO_DATES = [
        'received'=>'2026-12-14T15:10:00+03:00',
        'matching'=>'2026-12-14T15:40:00+03:00',
        'issued'=>'2026-12-15T10:20:00+03:00',
        'packing'=>'2026-12-15T11:15:00+03:00',
        'partial'=>'2026-12-17T14:30:00+03:00',
        'shipped'=>'2026-12-22T16:05:00+03:00',
        'delivered'=>'2026-12-23T12:15:00+03:00',
    ];
    private const DEMO_PAID_AT = '2026-12-15T11:00:00+03:00';

    public function __construct(private PDO $db, public readonly string $number = self::ORDER_NO) {}

    public static function isRepeat(string $number): bool
    {
        return strlen($number) === 6 && (int)$number > (int)self::ORDER_NO;
    }

    /** Only the completed orders of the single demo customer. */
    public function history(): array
    {
        return $this->db->query(
            "SELECT i.order_no AS number, i.number AS invoice, i.amount, i.payment,
                    a.occurred_at AS acceptedAt, d.occurred_at AS deliveredAt,
                    (SELECT COUNT(*) FROM invoice_lines l WHERE l.invoice_no = i.number) AS count
               FROM invoices i
               JOIN history_events a ON a.order_no = i.order_no AND a.name = 'received'
               JOIN history_events d ON d.order_no = i.order_no AND d.name = 'delivered'
              ORDER BY d.occurred_at DESC"
        )->fetchAll();
    }

    private function historicalDates(): array
    {
        $q = $this->db->prepare('SELECT name, occurred_at FROM history_events WHERE order_no = ? ORDER BY occurred_at');
        $q->execute([$this->number]);
        return $q->fetchAll(PDO::FETCH_KEY_PAIR) ?: throw new InputError('Такой заявки нет.');
    }

    private function invoice(): array
    {
        $stmt = $this->db->prepare('SELECT number, amount, payment FROM invoices WHERE order_no = ?');
        $stmt->execute([$this->number]);
        return $stmt->fetch() ?: throw new RuntimeException('Счёт не найден.');
    }

    public function verifiedPdf(): ?string
    {
        $stmt = $this->db->prepare('SELECT pdf, checksum FROM invoices WHERE order_no = ?');
        $stmt->execute([$this->number]);
        $row = $stmt->fetch();
        return $row && hash('sha256', $row['pdf']) === $row['checksum'] ? $row['pdf'] : null;
    }

    /** Project the same, stable follow-up in every paid example. A read never creates orders. */
    private function followUp(string $stage, array $issuedEvents): array
    {
        if ($stage !== 'matching') {
            throw new InputError('Для этой заявки пока идёт подбор товаров.');
        }
        $paid = (new self($this->db))->view('packing', $issuedEvents);
        $transfer = $paid['transfer'] ?? throw new InputError('Отдельной заявки на подбор нет.');
        $items = $transfer['items'];
        $amounts = array_filter(array_column($items, 'lineTotalKopecks'), 'is_int');
        return [
            'number'=>$this->number, 'parentNumber'=>$paid['number'], 'sourceRevision'=>$transfer['sourceRevision'],
            'payer'=>$paid['payer'], 'currency'=>$paid['currency'],
            'stage'=>$stage, 'archived'=>false,
            'demoDates'=>['received'=>$transfer['at'], 'matching'=>$transfer['at']],
            'shippedCount'=>0, 'processedCount'=>count($amounts), 'totalCount'=>count($items),
            'totalKopecks'=>$amounts ? array_sum($amounts) : null,
            'invoice'=>null, 'items'=>$items,
        ];
    }

    /** A repeat starts with a new number, its own timeline and no quote or payment. */
    public function fromRepeat(string $number, array $created): array
    {
        $base = (new self($this->db))->view('received');
        $base['number'] = $number;
        $base['repeatedFrom'] = $created['source'];
        $base['demoDates'] = ['received'=>$created['at']];
        $base['items'] = $created['items'];
        $base['totalCount'] = count($base['items']);
        return $base;
    }

    public function view(string $stage, array $issuedEvents = []): array
    {
        if ($this->number === self::FOLLOW_UP) {
            return $this->followUp($stage, $issuedEvents);
        }
        $archive = $this->number !== self::ORDER_NO;
        if ($archive && $stage !== 'delivered') {
            throw new InputError('История содержит только полученные заказы.');
        }
        $index = array_search($stage, array_keys(self::STAGES), true);
        if ($index === false) {
            throw new InputError('Нет такого этапа заявки.');
        }
        $dates = $archive ? $this->historicalDates() : array_slice(self::DEMO_DATES, 0, $index + 1, true);
        $offerStep = min(3, $index + 1);
        $paidAt = $dates['paid'] ?? (isset($dates['packing']) ? self::DEMO_PAID_AT : null);
        unset($dates['paid']);
        $order = $this->db->prepare('SELECT * FROM orders WHERE number = ?');
        $order->execute([$this->number]);
        $row = $order->fetch() ?: throw new RuntimeException('Заявка не найдена.');
        $doc = isset($dates['issued']) ? $this->invoice() : null;

        // A left join keeps every requested product visible before an offer exists.
        $stmt = $this->db->prepare(
            'SELECT l.line_no AS id, l.requested_name AS clientName, l.quantity, l.unit,
                    o.product AS supplierName, o.sku AS supplierSku, o.price AS unitPriceKopecks,
                    o.shipment AS shippingEta, i.line_no AS inInvoice,
                    i.product AS billedName, i.quantity AS billedQuantity, i.price AS billedPrice
               FROM request_lines l
          LEFT JOIN offers o ON o.order_no = l.order_no AND o.line_no = l.line_no AND o.available_step <= ?
          LEFT JOIN invoice_lines i ON i.order_no = l.order_no AND i.line_no = l.line_no AND i.invoice_no = ?
              WHERE l.order_no = ? ORDER BY l.line_no'
        );
        $stmt->execute([$offerStep, $doc['number'] ?? null, $this->number]);
        $items = $invoiceIds = $moved = [];
        $count = $sum = $billed = $shipped = 0;
        foreach ($stmt as $item) {
            $matched = $item['unitPriceKopecks'] !== null;
            $item['status'] = $matched ? 'matched' : 'pending';
            $item['lineTotalKopecks'] = $matched ? $item['unitPriceKopecks'] * $item['quantity'] : null;
            $item['inInvoice'] = $item['inInvoice'] !== null;
            $item['invoiceLine'] = null;
            $item['shippedAt'] = null;
            if ($item['inInvoice']) {
                $invoiceIds[] = $item['id'];
                $item['invoiceLine'] = [
                    'supplierName'=>$item['billedName'],
                    'quantity'=>$item['billedQuantity'],
                    'unitPriceKopecks'=>$item['billedPrice'],
                    'lineTotalKopecks'=>$item['billedPrice'] * $item['billedQuantity'],
                ];
                $billed += $item['invoiceLine']['lineTotalKopecks'];

                // Example only. The first dispatch contains the earlier shipment group.
                $dispatch = !$archive && str_starts_with($item['shippingEta'] ?? '', '2-3 ') ? 'partial' : 'shipped';
                $item['shippedAt'] = $dates[$dispatch] ?? null;
                if ($item['shippedAt']) {
                    ++$shipped;
                }
            }
            unset($item['billedName'], $item['billedQuantity'], $item['billedPrice']);
            if (!$archive && $paidAt && !$item['inInvoice']) {
                $moved[] = $item;
                continue;
            }
            if ($paidAt && $item['inInvoice']) {
                $item = array_replace($item, $item['invoiceLine']);
                $item['status'] = 'matched';
                $matched = true;
            }
            if ($matched) {
                $sum += $item['lineTotalKopecks'];
                ++$count;
            }
            $items[] = $item;
        }
        // Carry over only non-invoiced goods while the same document is valid.
        $sourceRevision = 0;
        if ($issuedEvents && !$archive && $paidAt) {
            $quote = Workflow::apply($this->view('issued'), $issuedEvents);
            if (($quote['invoice']['number'] ?? null) === $doc['number']) {
                $moved = array_values(array_filter($quote['items'], static fn($i) => !$i['inInvoice']));
                $sourceRevision = $quote['lastEditRevision'] ?? 0;
            }
        }
        if ($doc && $billed !== $doc['amount']) {
            throw new RuntimeException('Состав и итог счёта не совпадают.');
        }
        return [
            'number'=>$row['number'],
            'payer'=>[
                'name'=>$row['payer_name'], 'inn'=>$row['inn'], 'kpp'=>$row['kpp'],
                'address'=>$row['address'], 'email'=>$row['email'], 'isFictional'=>true,
            ],
            'currency'=>$row['currency'],
            'stage'=>$stage,
            'archived'=>$archive,
            'demoDates'=>$dates,
            'shippedCount'=>$shipped,
            'transfer'=>$moved ? ['number'=>self::FOLLOW_UP, 'at'=>$paidAt, 'items'=>$moved, 'sourceRevision'=>$sourceRevision] : null,
            'processedCount'=>$count,
            'totalCount'=>count($items),
            'totalKopecks'=>$count > 0 ? $sum : null,
            'invoice'=>$doc ? [
                'number'=>$doc['number'], 'amount'=>$doc['amount'], 'lines'=>$invoiceIds,
                'payment'=>$paidAt ? 'paid' : $doc['payment'], 'demoPaidAt'=>$paidAt,
                'training'=>true, 'url'=>'invoice.php'.($archive ? '?order='.$this->number : ''),
            ] : null,
            'items'=>$items,
        ];
    }
}
