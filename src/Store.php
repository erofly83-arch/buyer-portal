<?php
declare(strict_types=1);

namespace Portal;

use PDO;
use RuntimeException;
use Throwable;

/** Import the checked training data into an empty SQLite database. */
final class Store
{
    public static function connect(string $file): PDO
    {
        $db = new PDO('sqlite:'.$file, null, null, [
            PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        ]);
        $db->exec('PRAGMA foreign_keys = ON');
        return $db;
    }

    /** The server never writes to the application directory, even on first run. */
    public static function open(string $root): PDO
    {
        $file = $root.'/var/orders.sqlite';
        if (is_file($file)) {
            $db = self::connect($file);
        } else {
            $db = self::connect(':memory:');
            self::seed($db, $root.'/data');
        }
        $db->exec('PRAGMA query_only = ON');
        return $db;
    }

    public static function seed(PDO $db, string $dir): void
    {
        $read = static fn(string $name) => json_decode(file_get_contents($dir.'/'.$name), true, 16, JSON_THROW_ON_ERROR);
        $source = $read('order.json');
        $doc = $read('invoice.json');
        $payer = $source['payer'];
        $number = $source['number'];
        if (!$source['invoice']['isTraining'] || !$payer['isFictional'] ||
            $number !== $doc['order'] || $source['invoice']['number'] !== $doc['number'] ||
            count($source['items']) !== $source['totalCount']) {
            throw new RuntimeException('Неверные учебные данные.');
        }

        $pdf = file_get_contents($dir.'/invoice-demo.pdf');
        if (!$pdf || !str_starts_with($pdf, '%PDF-') || hash('sha256', $pdf) !== $doc['sha256']) {
            throw new RuntimeException('Проверьте оригинал PDF.');
        }
        $db->beginTransaction();
        try {
            $db->exec(file_get_contents(__DIR__.'/schema.sql'));
            $db->prepare('INSERT INTO orders VALUES(?,?,?,?,?,?,?)')->execute([
                $number, $source['currency'], $payer['name'], $payer['inn'], $payer['kpp'], $payer['address'], $payer['email']
            ]);
            $invoice = $db->prepare('INSERT INTO invoices VALUES(?,?,?,?,?,?)');
            $invoice->bindValue(1, $doc['number']);
            $invoice->bindValue(2, $number);
            $invoice->bindValue(3, $source['paymentStatus']);
            $invoice->bindValue(4, $doc['amount'], PDO::PARAM_INT);
            $invoice->bindValue(5, $doc['sha256']);
            $invoice->bindValue(6, $pdf, PDO::PARAM_LOB);
            $invoice->execute();
            $line = $db->prepare('INSERT INTO request_lines VALUES(?,?,?,?,?)');
            $offer = $db->prepare('INSERT INTO offers VALUES(?,?,?,?,?,?,?)');
            $snapshot = $db->prepare('INSERT INTO invoice_lines VALUES(?,?,?,?,?,?)');
            $sum = $billed = $processed = 0;
            foreach ($source['items'] as $item) {
                $id = $item['id'];
                $qty = $item['quantity'];
                $price = $item['unitPriceKopecks'];
                $line->execute([$number, $id, $item['clientName'], $qty, $item['unit']]);
                $included = in_array($id, $doc['lines'], true);
                if ($item['status'] === 'pending') {
                    if ($price !== null || $item['lineTotalKopecks'] !== null || $included) {
                        throw new RuntimeException('Позиция в подборе не может попасть в счёт.');
                    }
                    continue;
                }
                if ($item['status'] !== 'matched' || !is_int($price) || $qty * $price !== $item['lineTotalKopecks']) {
                    throw new RuntimeException('Проверьте цену и сумму позиции.');
                }
                // The first three offers simulate an earlier stage. No new prices are invented.
                $step = in_array($id, [1,2,3], true) ? 2 : 3;
                $offer->execute([$number, $id, $item['supplierSku'], $item['supplierName'], $price, $item['shippingEta'], $step]);
                ++$processed;
                $sum += $qty * $price;
                if ($included) {
                    $snapshot->execute([$doc['number'], $number, $id, $item['supplierName'], $qty, $price]);
                    $billed += $qty * $price;
                }
            }
            $rows = (int)$db->query('SELECT COUNT(*) FROM invoice_lines')->fetchColumn();
            if ($sum !== $source['totalKopecks'] || $processed !== $source['processedCount']
                || $billed !== $doc['amount'] || $rows !== count($doc['lines'])) {
                throw new RuntimeException('Расхождение итогов заявки или документа.');
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }
}
