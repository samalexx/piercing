<?php

namespace App\Api\V1\Controller;

use Piercing\Framework\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\JsonResponse;
use App\Config\Database;

class DashboardController extends AbstractController
{
    function summary(Request $request): JsonResponse
    {
        try { $this->requireAuth($request); } catch (\RuntimeException $e) { return $this->error($e->getMessage(), 401); }

        $period = $this->resolvePeriod($request);
        $today = date('Y-m-d');
        $range = $this->resolveRange($period, $this->resolveAnchorDate($request, $today));

        $db = Database::connect();

        $stmt = $db->prepare('
            SELECT
                COUNT(*) as total_records,
                COALESCE(SUM(total_price), 0) as total_price,
                COALESCE(SUM(total_master_income), 0) as total_master_income,
                COALESCE(AVG(total_price), 0) as avg_price_per_record
            FROM records
            WHERE record_date BETWEEN :start AND :end
              AND record_date <= :today
        ');
        $stmt->execute([':start' => $range['start'], ':end' => $range['end'], ':today' => $today]);
        $metrics = $stmt->fetch();

        // Расходы за период
        $stmtExp = $db->prepare('
            SELECT COALESCE(SUM(amount), 0) as total_expenses
            FROM master_expenses
            WHERE expense_date BETWEEN :start AND :end
        ');
        $stmtExp->execute([':start' => $range['start'], ':end' => $range['end']]);
        $expenses = $stmtExp->fetch();
        $totalExpenses = (float)$expenses['total_expenses'];

        $stmt = $db->prepare('
            SELECT p.name as platform, COUNT(*) as count, COALESCE(SUM(r.total_price), 0) as total
            FROM records r
            LEFT JOIN platforms p ON p.id = r.platform_id
            WHERE r.record_date BETWEEN :start AND :end
              AND r.record_date <= :today
            GROUP BY p.id, p.name
            ORDER BY total DESC
        ');
        $stmt->execute([':start' => $range['start'], ':end' => $range['end'], ':today' => $today]);
        $byPlatform = $stmt->fetchAll();

        $stmt = $db->prepare('
            SELECT pt.name as type, COUNT(*) as count, COALESCE(SUM(ri.price_snapshot), 0) as total
            FROM record_items ri
            JOIN records r ON r.id = ri.record_id
            JOIN piercing_types pt ON pt.id = ri.piercing_type_id
            WHERE r.record_date BETWEEN :start AND :end
              AND r.record_date <= :today
            GROUP BY pt.id, pt.name
            ORDER BY total DESC
        ');
        $stmt->execute([':start' => $range['start'], ':end' => $range['end'], ':today' => $today]);
        $byType = $stmt->fetchAll();

        $totalMasterIncome = (float)$metrics['total_master_income'];
        $netMasterIncome = $totalMasterIncome - $totalExpenses;

        return $this->success([
            'period'               => $period,
            'date_range'           => $range,
            // Дату берём с сервера: у клиента может быть другой часовой пояс
            'today'                => $today,
            'is_current'           => $this->isCurrentRange($range, $today),
            'total_records'        => (int)$metrics['total_records'],
            'total_price'          => (float)$metrics['total_price'],
            'total_master_income'  => $totalMasterIncome,
            'total_expenses'       => $totalExpenses,
            'net_master_income'    => round($netMasterIncome, 2),
            'avg_price_per_record' => round((float)$metrics['avg_price_per_record'], 2),
            'by_platform'          => $byPlatform,
            'by_piercing_type'     => $byType,
        ]);
    }

    function chart(Request $request): JsonResponse
    {
        try { $this->requireAuth($request); } catch (\RuntimeException $e) { return $this->error($e->getMessage(), 401); }

        $period = $this->resolvePeriod($request);
        $today = date('Y-m-d');
        $range = $this->resolveRange($period, $this->resolveAnchorDate($request, $today));

        // Будущие даты не запрашиваем — там заведомо нули
        $end = min($range['end'], $today);
        if ($range['start'] > $end) {
            return $this->success([]);
        }

        $db = Database::connect();
        $bindings = [':start' => $range['start'], ':end' => $end];

        if ($period === 'year') {
            $stmt = $db->prepare('
                SELECT
                    DATE_FORMAT(record_date, "%Y-%m") as label,
                    COUNT(*) as count,
                    COALESCE(SUM(total_price), 0) as total_price,
                    COALESCE(SUM(total_master_income), 0) as total_master_income
                FROM records
                WHERE record_date BETWEEN :start AND :end
                GROUP BY DATE_FORMAT(record_date, "%Y-%m")
                ORDER BY label ASC
            ');
            $stmt->execute($bindings);
            $labels = $this->monthLabels($range['start'], $end);
        } else {
            $stmt = $db->prepare('
                SELECT
                    record_date as label,
                    COUNT(*) as count,
                    COALESCE(SUM(total_price), 0) as total_price,
                    COALESCE(SUM(total_master_income), 0) as total_master_income
                FROM records
                WHERE record_date BETWEEN :start AND :end
                GROUP BY record_date
                ORDER BY label ASC
            ');
            $stmt->execute($bindings);
            $labels = $this->dayLabels($range['start'], $end);
        }

        return $this->success($this->fillGaps($labels, $stmt->fetchAll()));
    }

    private function resolvePeriod(Request $request): string
    {
        $period = (string)$request->query->get('period', 'month');

        return in_array($period, ['day', 'week', 'month', 'year'], true) ? $period : 'month';
    }

    /**
     * Пусто или мусор — берём сегодня, чтобы дашборд открывался на актуальных
     * данных. year/month остались для совместимости со старым фронтендом.
     */
    private function resolveAnchorDate(Request $request, string $today): string
    {
        $date = trim((string)$request->query->get('date', ''));
        if ($this->isValidDate($date)) {
            return $date;
        }

        $year = (int)$request->query->get('year', 0);
        $month = (int)$request->query->get('month', 0);
        if ($year >= 1970 && $month >= 1 && $month <= 12) {
            return sprintf('%04d-%02d-01', $year, $month);
        }
        if ($year >= 1970) {
            return sprintf('%04d-01-01', $year);
        }

        return $today;
    }

    /**
     * @return array{start: string, end: string}
     */
    private function resolveRange(string $period, string $date): array
    {
        $ts = strtotime($date);

        return match ($period) {
            'day'  => ['start' => $date, 'end' => $date],
            'week' => [
                'start' => date('Y-m-d', strtotime('monday this week', $ts)),
                'end'   => date('Y-m-d', strtotime('sunday this week', $ts)),
            ],
            'year' => ['start' => date('Y-01-01', $ts), 'end' => date('Y-12-31', $ts)],
            default => ['start' => date('Y-m-01', $ts), 'end' => date('Y-m-t', $ts)],
        };
    }

    // По этому флагу фронтенд решает, показывать ли кнопку «Сейчас»
    private function isCurrentRange(array $range, string $today): bool
    {
        return $range['start'] <= $today && $today <= $range['end'];
    }

    private function isValidDate(string $date): bool
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return $d !== false && $d->format('Y-m-d') === $date;
    }

    /**
     * Ставит нули в дни без записей, иначе Chart.js соединит 5-е и 10-е
     * прямой линией, будто между ними был доход.
     *
     * @param string[] $labels подписи по возрастанию
     * @param array<int, array> $rows строки из БД, только непустые периоды
     */
    private function fillGaps(array $labels, array $rows): array
    {
        $byLabel = [];
        foreach ($rows as $row) {
            $byLabel[(string)$row['label']] = $row;
        }

        $series = [];
        foreach ($labels as $label) {
            $row = $byLabel[$label] ?? null;
            $series[] = [
                'label'               => $label,
                'count'               => $row ? (int)$row['count'] : 0,
                'total_price'         => $row ? (float)$row['total_price'] : 0.0,
                'total_master_income' => $row ? (float)$row['total_master_income'] : 0.0,
            ];
        }

        // Страховка: запись вне диапазона не выбрасываем
        foreach ($rows as $row) {
            if (!in_array((string)$row['label'], $labels, true)) {
                $series[] = [
                    'label'               => (string)$row['label'],
                    'count'               => (int)$row['count'],
                    'total_price'         => (float)$row['total_price'],
                    'total_master_income' => (float)$row['total_master_income'],
                ];
            }
        }

        usort($series, fn(array $a, array $b) => strcmp($a['label'], $b['label']));

        return $series;
    }

    /**
     * @return string[] дни диапазона включительно, Y-m-d
     */
    private function dayLabels(string $start, string $end): array
    {
        if ($start > $end) {
            return [];
        }

        $labels = [];
        $cursor = new \DateTimeImmutable($start);
        $last = new \DateTimeImmutable($end);
        while ($cursor <= $last) {
            $labels[] = $cursor->format('Y-m-d');
            $cursor = $cursor->modify('+1 day');
        }

        return $labels;
    }

    /**
     * @return string[] месяцы диапазона включительно, Y-m
     */
    private function monthLabels(string $start, string $end): array
    {
        if ($start > $end) {
            return [];
        }

        $labels = [];
        $cursor = new \DateTimeImmutable(substr($start, 0, 7) . '-01');
        $lastLabel = substr($end, 0, 7);
        while ($cursor->format('Y-m') <= $lastLabel) {
            $labels[] = $cursor->format('Y-m');
            $cursor = $cursor->modify('+1 month');
        }

        return $labels;
    }

    function upcoming(Request $request): JsonResponse
    {
        try { $this->requireAuth($request); } catch (\RuntimeException $e) { return $this->error($e->getMessage(), 401); }

        $db = Database::connect();

        $today = date('Y-m-d');
        $endDate = date('Y-m-d', strtotime('+2 days'));

        $stmt = $db->prepare('
            SELECT r.id, r.client_name, r.record_date, r.record_time,
                   GROUP_CONCAT(DISTINCT pt.name SEPARATOR ", ") as piercing_types
            FROM records r
            LEFT JOIN record_items ri ON ri.record_id = r.id
            LEFT JOIN piercing_types pt ON pt.id = ri.piercing_type_id
            WHERE r.record_date BETWEEN :today AND :end_date
            GROUP BY r.id, r.client_name, r.record_date, r.record_time
            ORDER BY r.record_date ASC, r.record_time ASC
        ');
        $stmt->execute([':today' => $today, ':end_date' => $endDate]);
        $records = $stmt->fetchAll();

        return $this->success($records);
    }
}