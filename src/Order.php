<?php
declare(strict_types=1);

namespace Portal;

use PDO;
use RuntimeException;

final class Order
{
    public const STAGES = ['received'=>'Заявка принята', 'matching'=>'Подбор товаров', 'issued'=>'Счёт готов'];
    private const ORDER_NO = '853933';

    public function __construct(private PDO $db) {}

    private function invoice(): array
    {
        $stmt = $this->db->prepare('SELECT number, amount, payment FROM invoices WHERE order_no = ?');
        $stmt->execute([self::ORDER_NO]);
        return $stmt->fetch() ?: throw new RuntimeException('Счёт не найден.');
    }

    public function verifiedPdf(): ?string
    {
        $stmt = $this->db->prepare('SELECT pdf, checksum FROM invoices WHERE order_no = ?');
        $stmt->execute([self::ORDER_NO]);
        $row = $stmt->fetch();
        return $row && hash('sha256', $row['pdf']) === $row['checksum'] ? $row['pdf'] : null;
    }

    public function view(string $stage): array
    {
        $step = match ($stage) {
            'received'=>1, 'matching'=>2, 'issued'=>3,
            default=>throw new InputError('Нет такого этапа заявки.'),
        };
        $order = $this->db->prepare('SELECT * FROM orders WHERE number = ?');
        $order->execute([self::ORDER_NO]);
        $row = $order->fetch() ?: throw new RuntimeException('Заявка не найдена.');
        $doc = $step === 3 ? $this->invoice() : null;

        // A left join keeps every requested product visible before an offer exists.
        $stmt = $this->db->prepare(
            'SELECT l.line_no AS id, l.requested_name AS clientName, l.quantity, l.unit,
                    o.product AS supplierName, o.sku AS supplierSku, o.price AS unitPriceKopecks,
                    o.shipment AS shippingEta, i.line_no AS inInvoice
               FROM request_lines l
          LEFT JOIN offers o ON o.order_no = l.order_no AND o.line_no = l.line_no AND o.available_step <= ?
          LEFT JOIN invoice_lines i ON i.order_no = l.order_no AND i.line_no = l.line_no AND i.invoice_no = ?
              WHERE l.order_no = ? ORDER BY l.line_no'
        );
        $stmt->execute([$step, $doc['number'] ?? null, self::ORDER_NO]);
        $items = $invoiceIds = [];
        $count = $sum = 0;
        foreach ($stmt as $item) {
            $matched = $item['unitPriceKopecks'] !== null;
            $item['status'] = $matched ? 'matched' : 'pending';
            $item['lineTotalKopecks'] = $matched ? $item['unitPriceKopecks'] * $item['quantity'] : null;
            if ($matched) {
                $sum += $item['lineTotalKopecks'];
                ++$count;
            }
            $item['inInvoice'] = $item['inInvoice'] !== null;
            if ($item['inInvoice']) {
                $invoiceIds[] = $item['id'];
            }
            $items[] = $item;
        }
        return [
            'number'=>$row['number'],
            'payer'=>[
                'name'=>$row['payer_name'], 'inn'=>$row['inn'], 'kpp'=>$row['kpp'],
                'address'=>$row['address'], 'email'=>$row['email'], 'isFictional'=>true,
            ],
            'currency'=>$row['currency'],
            'stage'=>$stage,
            'processedCount'=>$count,
            'totalCount'=>count($items),
            'totalKopecks'=>$count > 0 ? $sum : null,
            'invoice'=>$doc ? [
                'number'=>$doc['number'], 'amount'=>$doc['amount'], 'lines'=>$invoiceIds,
                'payment'=>$doc['payment'], 'training'=>true, 'url'=>'invoice.php',
            ] : null,
            'items'=>$items,
        ];
    }
}
