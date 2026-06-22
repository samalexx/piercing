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

        $period = $request->query->get('period', 'month');
        $date = $request->query->get('date', date('Y-m-d'));
        $today = date('Y-m-d');

        $dateRanges = [
            'day'   => ['start' => $date, 'end' => $date],
            'week'  => ['start' => date('Y-m-d', strtotime('monday this week', strtotime($date))), 'end' => date('Y-m-d', strtotime('sunday this week', strtotime($date)))],
            'month' => ['start' => date('Y-m-01', strtotime($date)), 'end' => date('Y-m-t', strtotime($date))],
            'year'  => ['start' => date('Y-01-01', strtotime($date)), 'end' => date('Y-12-31', strtotime($date))],
        ];

        $range = $dateRanges[$period] ?? $dateRanges['month'];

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

        // Get total expenses for the period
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

        $period = $request->query->get('period', 'month');
        $year = (int)$request->query->get('year', (int)date('Y'));
        $month = (int)$request->query->get('month', (int)date('m'));
        $today = date('Y-m-d');

        $db = Database::connect();

        if ($period === 'year') {
            $stmt = $db->prepare('
                SELECT
                    DATE_FORMAT(record_date, "%Y-%m") as label,
                    COUNT(*) as count,
                    COALESCE(SUM(total_price), 0) as total_price,
                    COALESCE(SUM(total_master_income), 0) as total_master_income
                FROM records
                WHERE YEAR(record_date) = :year
                  AND record_date <= :today
                GROUP BY DATE_FORMAT(record_date, "%Y-%m")
                ORDER BY label ASC
            ');
            $stmt->execute([':year' => $year, ':today' => $today]);
        } else {
            $stmt = $db->prepare('
                SELECT
                    record_date as label,
                    COUNT(*) as count,
                    COALESCE(SUM(total_price), 0) as total_price,
                    COALESCE(SUM(total_master_income), 0) as total_master_income
                FROM records
                WHERE YEAR(record_date) = :year AND MONTH(record_date) = :month
                  AND record_date <= :today
                GROUP BY record_date
                ORDER BY label ASC
            ');
            $stmt->execute([':year' => $year, ':month' => $month, ':today' => $today]);
        }

        return $this->success($stmt->fetchAll());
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