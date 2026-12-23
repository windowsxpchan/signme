<?php
declare(strict_types=1);

namespace OCA\SignMe\Service;

use OCA\SignMe\Db\Store;
use OCP\IUser;

/**
 * Sending statistics: how many envelopes were sent and how they ended, how long signing
 * takes, and the same broken down by sender, template and month. Drafts are left out.
 */
class ReportService
{
    public const RANGES = ['30', '90', '365', 'all'];

    public function __construct(
        private Store $store,
        private AccessService $access,
        private NotifyService $notify,
    ) {
    }

    /** null: everyone (only for people who oversee all envelopes); otherwise these senders. */
    public function owners(IUser $me, string $scope): ?array
    {
        return $scope === 'all' && $this->access->canOversee($me) ? null : [$me->getUID()];
    }

    /** [from, to] as stored timestamps (to is exclusive), from the range code. */
    public static function window(string $range, ?int $now = null): array
    {
        $now ??= time();
        if (!in_array($range, self::RANGES, true)) $range = '90';
        return [$range === 'all' ? null : gmdate('Y-m-d\TH:i:s\Z', $now - (int) $range * 86400), null];
    }

    private static function ts(?string $t): ?int
    {
        if (!$t) return null;
        $v = strtotime($t);
        return $v === false ? null : $v;
    }

    private static function median(array $v): ?float
    {
        if (!$v) return null;
        sort($v);
        $n = count($v);
        return $n % 2 ? (float) $v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2;
    }

    /** One row per envelope with the numbers the report needs. */
    public function rows(?array $owners, string $range): array
    {
        [$from, $to] = self::window($range);
        $envs = $this->store->reportEnvelopes($owners, $from, $to);
        $recips = $this->store->recipientsOf(array_map(fn($e) => (int) $e['id'], $envs));
        $templates = [];
        $out = [];
        foreach ($envs as $e) {
            $rs = $recips[(int) $e['id']] ?? [];
            $sent = self::ts($e['sent_at']);
            $done = self::ts($e['completed_at']);
            $views = array_filter(array_map(fn($r) => self::ts($r['viewed_at']), $rs));
            $tid = $e['template_id'] !== null ? (int) $e['template_id'] : null;
            if ($tid !== null && !array_key_exists($tid, $templates)) {
                $templates[$tid] = $this->store->template($tid)['name'] ?? null;
            }
            $out[] = [
                'uid' => $e['uid'],
                'title' => $e['title'],
                'owner' => $e['owner_uid'],
                'status' => $e['status'],
                'sentAt' => $e['sent_at'],
                'completedAt' => $e['completed_at'],
                'hoursToComplete' => $sent && $done ? round(($done - $sent) / 3600, 2) : null,
                'hoursToFirstView' => $sent && $views ? round((min($views) - $sent) / 3600, 2) : null,
                'recipients' => count($rs),
                'signed' => count(array_filter($rs, fn($r) => $r['status'] === 'signed')),
                'template' => $tid !== null ? ($templates[$tid] ?? L::t('(deleted template)')) : null,
                'bulk' => $e['batch_id'] !== null,
            ];
        }
        return $out;
    }

    public function summary(?array $owners, string $range): array
    {
        $rows = $this->rows($owners, $range);
        $count = fn(array $rs, string $st) => count(array_filter($rs, fn($r) => $r['status'] === $st));
        $finished = fn(array $rs) => count(array_filter($rs, fn($r) => in_array($r['status'], ['completed', 'declined', 'voided', 'expired'], true)));
        $rate = function (array $rs) use ($count, $finished) {
            $f = $finished($rs);
            return $f ? round(100 * $count($rs, 'completed') / $f) : null;
        };
        $hours = fn(array $rs) => array_values(array_filter(array_column($rs, 'hoursToComplete'), fn($h) => $h !== null));

        $group = function (string $key) use ($rows, $count, $rate, $hours) {
            $g = [];
            foreach ($rows as $r) {
                if ($r[$key] === null) continue;
                $g[$r[$key]][] = $r;
            }
            $out = [];
            foreach ($g as $k => $rs) {
                $out[] = ['key' => (string) $k, 'sent' => count($rs), 'completed' => $count($rs, 'completed'), 'waiting' => $count($rs, 'sent'),
                    'rate' => $rate($rs), 'medianHours' => self::median($hours($rs))];
            }
            usort($out, fn($a, $b) => $b['sent'] <=> $a['sent'] ?: strcasecmp($a['key'], $b['key']));
            return array_slice($out, 0, 50);
        };
        $bySender = $group('owner');
        foreach ($bySender as &$s) {
            $s['name'] = $this->notify->displayName($s['key']);
        }
        unset($s);

        // Sent and completed per month, oldest first, up to 12 months.
        $months = [];
        foreach ($rows as $r) {
            if ($r['sentAt']) $months[substr($r['sentAt'], 0, 7)]['sent'] = ($months[substr($r['sentAt'], 0, 7)]['sent'] ?? 0) + 1;
            if ($r['completedAt']) $months[substr($r['completedAt'], 0, 7)]['completed'] = ($months[substr($r['completedAt'], 0, 7)]['completed'] ?? 0) + 1;
        }
        ksort($months);
        $months = array_slice($months, -12, null, true);
        $monthly = [];
        foreach ($months as $m => $v) {
            $monthly[] = ['month' => $m, 'sent' => $v['sent'] ?? 0, 'completed' => $v['completed'] ?? 0];
        }

        $h = $hours($rows);
        $views = array_values(array_filter(array_column($rows, 'hoursToFirstView'), fn($v) => $v !== null));
        return [
            'range' => $range,
            'sent' => count($rows),
            'completed' => $count($rows, 'completed'),
            'waiting' => $count($rows, 'sent'),
            'declined' => $count($rows, 'declined'),
            'voided' => $count($rows, 'voided'),
            'expired' => $count($rows, 'expired'),
            'completionRate' => $rate($rows),
            'medianHoursToComplete' => self::median($h),
            'averageHoursToComplete' => $h ? round(array_sum($h) / count($h), 2) : null,
            'medianHoursToFirstView' => self::median($views),
            'bulkSent' => count(array_filter($rows, fn($r) => $r['bulk'])),
            'bySender' => $bySender,
            'byTemplate' => $group('template'),
            'monthly' => $monthly,
        ];
    }

    /** CSV of every envelope in the report. */
    public function csv(?array $owners, string $range): string
    {
        $rows = $this->rows($owners, $range);
        $names = [];
        $data = [];
        foreach ($rows as $r) {
            $names[$r['owner']] ??= $this->notify->displayName($r['owner']);
            $data[] = [$r['uid'], $r['title'], $names[$r['owner']], $r['status'], $r['sentAt'], $r['completedAt'], $r['hoursToComplete'], $r['hoursToFirstView'],
                $r['recipients'], $r['signed'], $r['template'], $r['bulk']];
        }
        return Csv::build(['id', 'title', 'sender', 'status', 'sent_at', 'completed_at', 'hours_to_complete', 'hours_to_first_view', 'recipients', 'signed', 'template', 'bulk_send'], $data);
    }

    /** Human-friendly duration from hours. */
    public static function duration(?float $hours): string
    {
        if ($hours === null) return '—';
        if ($hours < 1) return L::n('%n minute', '%n minutes', max(1, (int) round($hours * 60)));
        if ($hours < 48) return L::n('%n hour', '%n hours', (int) round($hours));
        return L::n('%n day', '%n days', (int) round($hours / 24));
    }
}
