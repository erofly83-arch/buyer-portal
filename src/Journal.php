<?php
declare(strict_types=1);

namespace Portal;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PDO;
use Throwable;

final class StaleOrder extends DomainException {}

/** Private changes per browser, order and demo scenario. Never write into the shared sample. */
final class Journal
{
    private function __construct(private PDO $db, private string $owner) {}

    public static function open(string $root, string $owner, bool $write = false): ?self
    {
        $folder = getenv('PORTAL_ACTIVITY_DIR') ?: $root.'/var';
        $path = $folder.'/activity.sqlite';
        if (!$write && !is_file($path)) {
            return null;
        }
        if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0700, true) && !is_dir(dirname($path))) {
            throw new \RuntimeException('Нет хранилища событий.');
        }
        $db = Store::connect($path);
        $db->exec('PRAGMA busy_timeout = 3500');
        if (!$write) {
            $db->exec('PRAGMA query_only = ON');
            // Another customer's first submission may still be creating the schema.
            if (!$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='events'")->fetchColumn()) {
                return null;
            }
            return new self($db, $owner);
        }
        // Use the same portable SQLite table layout as the original order tables.
        $db->exec('CREATE TABLE IF NOT EXISTS events (
            owner TEXT NOT NULL, number TEXT NOT NULL, scenario TEXT NOT NULL,
            revision INTEGER NOT NULL, created INTEGER NOT NULL, payload TEXT NOT NULL,
            PRIMARY KEY (owner, number, scenario, revision)
        )');
        return new self($db, $owner);
    }

    private function key(array $base): array
    {
        // A revised source list cannot receive changes from another composition.
        $scenario = $base['stage'];
        if (!empty($base['sourceRevision'])) {
            $scenario .= '-'.$base['sourceRevision'];
        }
        return [$this->owner, $base['number'], $scenario];
    }

    public function read(array $base): array
    {
        $q = $this->db->prepare('SELECT payload FROM events
            WHERE owner = ? AND number = ? AND scenario = ? AND revision > 0 ORDER BY revision');
        $q->execute($this->key($base));
        $events = [];
        while (($payload = $q->fetchColumn()) !== false) {
            $events[] = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
        }
        return $events;
    }

    /** Revision zero is the immutable starting composition of a repeat, outside the undo stack. */
    private function creations(?string $number = null): array
    {
        $sql = 'SELECT number, payload FROM events WHERE owner = ? AND revision = 0';
        $q = $this->db->prepare($sql.($number !== null ? ' AND number = ?' : ' ORDER BY number DESC'));
        $q->execute($number !== null ? [$this->owner, $number] : [$this->owner]);
        $result = [];
        foreach ($q as $row) {
            $result[$row['number']] = json_decode($row['payload'], true, 16, JSON_THROW_ON_ERROR);
        }
        return $result;
    }

    public function repeats(Order $model): array
    {
        $result = [];
        foreach ($this->creations() as $number=>$created) {
            $base = $model->fromRepeat((string)$number, $created);
            $result[] = Workflow::apply($base, $this->read($base));
        }
        return $result;
    }

    public function base(Order $model, string $stage): array
    {
        if (Order::isRepeat($model->number)) {
            $created = $this->creations($model->number)[$model->number] ?? null;
            if (!$created || $stage !== 'received') {
                throw new InputError('Такой заявки нет.');
            }
            return $model->fromRepeat($model->number, $created);
        }
        $linked = $model->number === Order::FOLLOW_UP || ($model->number === Order::ORDER_NO
            && in_array($stage, ['packing', 'partial', 'shipped', 'delivered'], true));
        $issued = $linked ? $this->read(['number'=>Order::ORDER_NO, 'stage'=>'issued']) : [];
        return $model->view($stage, $issued);
    }

    /** This executes under the same write lock as the revision and duplicate checks. */
    private function repeat(Order $model, array $source, array $input): array
    {
        $request = $input['requestId'] ?? null;
        if (!is_string($request) || !preg_match('/^[a-z0-9-]{16,64}$/iD', $request)) {
            throw new DomainException('Откройте повтор заказа ещё раз.');
        }
        $items = Workflow::repeatLines($source, $input['changes'] ?? []);
        $created = $this->creations();
        foreach ($created as $no=>$old) {
            if ($old['requestId'] !== $request) continue;
            if ($old['source'] !== $source['number'] || $old['items'] !== $items) {
                throw new StaleOrder('Заявка уже создана. Проверьте раздел «Мои заявки».');
            }
            $base = $model->fromRepeat((string)$no, $old);
            return Workflow::apply($base, $this->read($base));
        }
        $number = (string)(1 + (int)(array_key_first($created) ?? Order::ORDER_NO));
        if (count($created) >= 150) {
            throw new DomainException('Достигнут лимит заявок в демо.');
        }
        $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Moscow'));
        $seed = ['source'=>$source['number'], 'requestId'=>$request, 'items'=>$items, 'at'=>$now->format(DATE_ATOM)];
        $q = $this->db->prepare('INSERT INTO events VALUES(?,?,?,?,?,?)');
        $q->execute([$this->owner, $number, 'received', 0, $now->getTimestamp(),
            json_encode($seed, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        return Workflow::apply($model->fromRepeat($number, $seed), []);
    }

    public function submit(Order $model, string $stage, array $input): array
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            // Expire whole timelines together so a partial sequence can never be replayed.
            $purge = $this->db->prepare('DELETE FROM events WHERE owner IN
                (SELECT owner FROM events GROUP BY owner HAVING MAX(created) < ?)');
            $purge->bindValue(1, time() - 7 * 86400, PDO::PARAM_INT);
            $purge->execute();
            $base = $this->base($model, $stage);
            $events = $this->read($base);
            $current = Workflow::apply($base, $events);
            $version = $current['revision'];
            if (($input['revision'] ?? null) !== $version
                || ($input['sourceRevision'] ?? 0) !== ($base['sourceRevision'] ?? 0)) {
                throw new StaleOrder('Заявка изменилась в другой вкладке. Обновите страницу и проверьте её ещё раз.');
            }
            if ($input['action'] === 'repeat') {
                $result = $this->repeat($model, $current, $input);
                $this->db->exec('COMMIT');
                return $result;
            }
            if ($version >= 150) {
                throw new DomainException('Достигнут лимит изменений в демо.');
            }
            $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Moscow'));
            $event = Workflow::event($current, $input) + [
                'revision'=>$version + 1,
                'at'=>$now->format(DATE_ATOM),
            ];
            $events[] = $event;
            $result = Workflow::apply($base, $events);
            $query = $this->db->prepare('INSERT INTO events VALUES(?,?,?,?,?,?)');
            $query->execute([...$this->key($base), $version + 1, $now->getTimestamp(),
                json_encode($event, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
            $this->db->exec('COMMIT');
            return $result;
        } catch (Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }
}
