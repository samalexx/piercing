<?php

namespace App\Api\V1\Controller;

use Piercing\Framework\Controller\AbstractController;
use Piercing\Framework\Excel\XlsxWriter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use App\Config\Database;

class ReportController extends AbstractController
{
    // Дольше двух месяцев — группируем по месяцам, иначе выйдет 365 строк
    private const MONTHLY_GROUPING_THRESHOLD_DAYS = 62;

    // GET /api/v1/reports/income
    function income(Request $request): JsonResponse
    {
        try { $this->requireAuth($request); } catch (\RuntimeException $e) { return $this->error($e->getMessage(), 401); }

        try {
            $report = $this->buildIncomeReport($request);
        } catch (\InvalidArgumentException $e) {
            return $this->error($e->getMessage());
        }

        return $this->success($report);
    }

    // GET /api/v1/reports/income/export
    function exportIncome(Request $request): Response
    {
        try { $this->requireAuth($request); } catch (\RuntimeException $e) { return $this->error($e->getMessage(), 401); }

        try {
            $report = $this->buildIncomeReport($request);
        } catch (\InvalidArgumentException $e) {
            return $this->error($e->getMessage());
        }

        $xlsx = $this->renderXlsx($report);

        $filename = sprintf(
            'income-report_%s_%s.xlsx',
            $report['date_range']['start'],
            $report['date_range']['end']
        );

        return new Response($xlsx, 200, [
            'Content-Type'                  => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition'           => 'attachment; filename="' . $filename . '"',
            'Content-Length'                => (string)strlen($xlsx),
            'Cache-Control'                 => 'no-store, no-cache, must-revalidate',
            'Access-Control-Allow-Origin'   => '*',
            'Access-Control-Expose-Headers' => 'Content-Disposition',
        ]);
    }

    /**
     * @throws \InvalidArgumentException при некорректных датах
     */
    private function buildIncomeReport(Request $request): array
    {
        $status = (string)$request->query->get('status', 'all');
        if (!in_array($status, ['all', 'active', 'clarification', 'completed'], true)) {
            $status = 'all';
        }

        $range = $this->resolveRange($request);
        $today = date('Y-m-d');

        // Считаем по прошедшим датам, иначе будущие записи завысят доход
        $end = min($range['end'], $today);
        $hasData = $end >= $range['start'];

        $groupByMonth = $this->rangeLengthInDays($range) > self::MONTHLY_GROUPING_THRESHOLD_DAYS;

        $db = Database::connect();

        $statusSql = " AND r.status <> 'cancelled'";
        $statusBinding = [];
        if ($status !== 'all') {
            $statusSql = ' AND r.status = :status';
            $statusBinding[':status'] = $status;
        }

        $base = [':start' => $range['start'], ':end' => $end] + $statusBinding;

        $totals = [
            'total_records'        => 0,
            'total_price'          => 0.0,
            'total_master_income'  => 0.0,
            'avg_price_per_record' => 0.0,
        ];
        $byPlatform = [];
        $byType = [];
        $byStatus = [];
        $timeline = [];
        $records = [];

        if ($hasData) {
            $stmt = $db->prepare('
                SELECT
                    COUNT(*) as total_records,
                    COALESCE(SUM(r.total_price), 0) as total_price,
                    COALESCE(SUM(r.total_master_income), 0) as total_master_income,
                    COALESCE(AVG(r.total_price), 0) as avg_price_per_record
                FROM records r
                WHERE r.record_date BETWEEN :start AND :end
            ' . $statusSql);
            $stmt->execute($base);
            $metrics = $stmt->fetch();

            $totals = [
                'total_records'        => (int)$metrics['total_records'],
                'total_price'          => round((float)$metrics['total_price'], 2),
                'total_master_income'  => round((float)$metrics['total_master_income'], 2),
                'avg_price_per_record' => round((float)$metrics['avg_price_per_record'], 2),
            ];

            $stmt = $db->prepare('
                SELECT COALESCE(p.name, "Не указана") as platform,
                       COUNT(*) as count,
                       COALESCE(SUM(r.total_price), 0) as total_price,
                       COALESCE(SUM(r.total_master_income), 0) as total_master_income
                FROM records r
                LEFT JOIN platforms p ON p.id = r.platform_id
                WHERE r.record_date BETWEEN :start AND :end
            ' . $statusSql . '
                GROUP BY p.id, p.name
                ORDER BY total_price DESC
            ');
            $stmt->execute($base);
            $byPlatform = $stmt->fetchAll();

            $stmt = $db->prepare('
                SELECT pt.name as type,
                       COALESCE(SUM(ri.quantity), 0) as count,
                       COALESCE(SUM(ri.price_snapshot * ri.quantity), 0) as total_price
                FROM record_items ri
                JOIN records r ON r.id = ri.record_id
                JOIN piercing_types pt ON pt.id = ri.piercing_type_id
                WHERE r.record_date BETWEEN :start AND :end
            ' . $statusSql . '
                GROUP BY pt.id, pt.name
                ORDER BY total_price DESC
            ');
            $stmt->execute($base);
            $byType = $stmt->fetchAll();

            $stmt = $db->prepare('
                SELECT r.status,
                       COUNT(*) as count,
                       COALESCE(SUM(r.total_price), 0) as total_price,
                       COALESCE(SUM(r.total_master_income), 0) as total_master_income
                FROM records r
                WHERE r.record_date BETWEEN :start AND :end
            ' . $statusSql . '
                GROUP BY r.status
                ORDER BY total_price DESC
            ');
            $stmt->execute($base);
            $byStatus = $stmt->fetchAll();

            $groupExpr = $groupByMonth
                ? 'DATE_FORMAT(r.record_date, "%Y-%m")'
                : 'r.record_date';

            $stmt = $db->prepare('
                SELECT ' . $groupExpr . ' as label,
                       COUNT(*) as count,
                       COALESCE(SUM(r.total_price), 0) as total_price,
                       COALESCE(SUM(r.total_master_income), 0) as total_master_income
                FROM records r
                WHERE r.record_date BETWEEN :start AND :end
            ' . $statusSql . '
                GROUP BY label
                ORDER BY label ASC
            ');
            $stmt->execute($base);
            $timeline = $stmt->fetchAll();

            $stmt = $db->prepare('
                SELECT r.id, r.client_name, r.description, r.record_date, r.record_time,
                       COALESCE(p.name, "Не указана") as platform_name, r.platform_user,
                       r.total_price, r.total_master_income, r.status,
                       pp.name as period_name,
                       GROUP_CONCAT(
                           CONCAT(pt.name, IF(ri.quantity > 1, CONCAT(" x", ri.quantity), ""))
                           ORDER BY pt.name SEPARATOR ", "
                       ) as piercing_types
                FROM records r
                LEFT JOIN platforms p ON p.id = r.platform_id
                LEFT JOIN pricing_periods pp ON pp.id = r.pricing_period_id
                LEFT JOIN record_items ri ON ri.record_id = r.id
                LEFT JOIN piercing_types pt ON pt.id = ri.piercing_type_id
                WHERE r.record_date BETWEEN :start AND :end
            ' . $statusSql . '
                GROUP BY r.id, r.client_name, r.description, r.record_date, r.record_time,
                         p.name, r.platform_user, r.total_price, r.total_master_income,
                         r.status, pp.name
                ORDER BY r.record_date ASC, r.record_time ASC
            ');
            $stmt->execute($base);
            $records = $stmt->fetchAll();
        }

        // Расходы берём за весь период: задним числом их не планируют
        $stmt = $db->prepare('
            SELECT id, item_name, amount, expense_date, comment
            FROM master_expenses
            WHERE expense_date BETWEEN :start AND :end
            ORDER BY expense_date ASC, id ASC
        ');
        $stmt->execute([':start' => $range['start'], ':end' => $range['end']]);
        $expenseRows = $stmt->fetchAll();

        $totalExpenses = 0.0;
        foreach ($expenseRows as $row) {
            $totalExpenses += (float)$row['amount'];
        }
        $totalExpenses = round($totalExpenses, 2);

        return [
            'status'               => $status,
            'date_range'           => ['start' => $range['start'], 'end' => $range['end']],
            'days_in_range'        => $this->rangeLengthInDays($range),
            'group_by'             => $groupByMonth ? 'month' : 'day',
            'income_counted_until' => $end,
            'generated_at'         => date('Y-m-d H:i:s'),
            'total_records'        => $totals['total_records'],
            'total_price'          => $totals['total_price'],
            'total_master_income'  => $totals['total_master_income'],
            'total_expenses'       => $totalExpenses,
            'net_master_income'    => round($totals['total_master_income'] - $totalExpenses, 2),
            'avg_price_per_record' => $totals['avg_price_per_record'],
            'timeline'             => $timeline,
            'by_platform'          => $byPlatform,
            'by_piercing_type'     => $byType,
            'by_status'            => $byStatus,
            'expenses'             => $expenseRows,
            'records'              => $records,
        ];
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function resolveRange(Request $request): array
    {
        $from = trim((string)$request->query->get('date_from', ''));
        $to   = trim((string)$request->query->get('date_to', ''));

        if ($from === '' || $to === '') {
            throw new \InvalidArgumentException('Укажите период отчёта: date_from и date_to');
        }
        if (!$this->isValidDate($from) || !$this->isValidDate($to)) {
            throw new \InvalidArgumentException('Некорректные даты: ожидается формат ГГГГ-ММ-ДД');
        }
        if ($from > $to) {
            throw new \InvalidArgumentException('Дата начала не может быть позже даты окончания');
        }

        return ['start' => $from, 'end' => $to];
    }

    private function rangeLengthInDays(array $range): int
    {
        $start = new \DateTimeImmutable($range['start']);
        $end = new \DateTimeImmutable($range['end']);

        return $start->diff($end)->days + 1;
    }

    private function isValidDate(string $date): bool
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $d !== false && $d->format('Y-m-d') === $date;
    }

    // Три листа: сводка, детализация записей, расходы
    private function renderXlsx(array $report): string
    {
        $xlsx = new XlsxWriter();

        $this->writeSummarySheet($xlsx, $report);
        $this->writeRecordsSheet($xlsx, $report);
        $this->writeExpensesSheet($xlsx, $report);

        return $xlsx->output();
    }

    private function writeSummarySheet(XlsxWriter $xlsx, array $report): void
    {
        $sheet = $xlsx->addSheet('Сводка', [34, 18, 22, 24], 0);

        $xlsx->addRow($sheet, [XlsxWriter::text('Отчёт по доходам', 'title')]);
        $xlsx->addRow($sheet);

        $xlsx->addRow($sheet, [
            XlsxWriter::text('Период', 'label'),
            XlsxWriter::date($report['date_range']['start']),
            XlsxWriter::date($report['date_range']['end']),
            XlsxWriter::text($report['days_in_range'] . ' дн.'),
        ]);
        $xlsx->addRow($sheet, [XlsxWriter::text('Доход учтён до', 'label'), XlsxWriter::date($report['income_counted_until'])]);
        $xlsx->addRow($sheet, [XlsxWriter::text('Статус записей', 'label'), XlsxWriter::text($this->statusLabel($report['status']))]);
        $xlsx->addRow($sheet, [XlsxWriter::text('Сформирован', 'label'), XlsxWriter::text($report['generated_at'])]);
        $xlsx->addRow($sheet);

        $this->writeSection($xlsx, $sheet, 'ИТОГИ', 4);
        $xlsx->addRow($sheet, [XlsxWriter::text('Показатель', 'header'), XlsxWriter::text('Значение', 'header')]);
        $xlsx->addRow($sheet, [XlsxWriter::text('Количество записей'), XlsxWriter::int($report['total_records'])]);
        $xlsx->addRow($sheet, [XlsxWriter::text('Общая сумма, руб.'), XlsxWriter::money($report['total_price'])]);
        $xlsx->addRow($sheet, [XlsxWriter::text('Доход мастера, руб.'), XlsxWriter::money($report['total_master_income'])]);
        $xlsx->addRow($sheet, [XlsxWriter::text('Расходы мастера, руб.'), XlsxWriter::money($report['total_expenses'])]);
        $xlsx->addRow($sheet, [XlsxWriter::text('Чистый доход мастера, руб.', 'label'), XlsxWriter::money($report['net_master_income'], true)]);
        $xlsx->addRow($sheet, [XlsxWriter::text('Средний чек, руб.'), XlsxWriter::money($report['avg_price_per_record'])]);
        $xlsx->addRow($sheet);

        $byMonth = $report['group_by'] === 'month';
        $this->writeSection($xlsx, $sheet, $byMonth ? 'ДИНАМИКА ПО МЕСЯЦАМ' : 'ДИНАМИКА ПО ДНЯМ', 4);
        $xlsx->addRow($sheet, [
            XlsxWriter::text($byMonth ? 'Месяц' : 'Дата', 'header'),
            XlsxWriter::text('Записей', 'header'),
            XlsxWriter::text('Общая сумма, руб.', 'header'),
            XlsxWriter::text('Доход мастера, руб.', 'header'),
        ]);
        foreach ($report['timeline'] as $row) {
            $xlsx->addRow($sheet, [
                $byMonth ? XlsxWriter::text($row['label']) : XlsxWriter::date($row['label']),
                XlsxWriter::int($row['count']),
                XlsxWriter::money($row['total_price']),
                XlsxWriter::money($row['total_master_income']),
            ]);
        }
        $this->writeEmptyNotice($xlsx, $sheet, $report['timeline']);
        $xlsx->addRow($sheet);

        $this->writeSection($xlsx, $sheet, 'ПО ПЛАТФОРМАМ', 4);
        $xlsx->addRow($sheet, [
            XlsxWriter::text('Платформа', 'header'),
            XlsxWriter::text('Записей', 'header'),
            XlsxWriter::text('Общая сумма, руб.', 'header'),
            XlsxWriter::text('Доход мастера, руб.', 'header'),
        ]);
        foreach ($report['by_platform'] as $row) {
            $xlsx->addRow($sheet, [
                XlsxWriter::text($row['platform']),
                XlsxWriter::int($row['count']),
                XlsxWriter::money($row['total_price']),
                XlsxWriter::money($row['total_master_income']),
            ]);
        }
        $this->writeEmptyNotice($xlsx, $sheet, $report['by_platform']);
        $xlsx->addRow($sheet);

        $this->writeSection($xlsx, $sheet, 'ПО ТИПАМ ПИРСИНГА', 3);
        $xlsx->addRow($sheet, [
            XlsxWriter::text('Тип пирсинга', 'header'),
            XlsxWriter::text('Количество', 'header'),
            XlsxWriter::text('Сумма, руб.', 'header'),
        ]);
        foreach ($report['by_piercing_type'] as $row) {
            $xlsx->addRow($sheet, [
                XlsxWriter::text($row['type']),
                XlsxWriter::int($row['count']),
                XlsxWriter::money($row['total_price']),
            ]);
        }
        $this->writeEmptyNotice($xlsx, $sheet, $report['by_piercing_type']);
        $xlsx->addRow($sheet);

        $this->writeSection($xlsx, $sheet, 'ПО СТАТУСАМ', 4);
        $xlsx->addRow($sheet, [
            XlsxWriter::text('Статус', 'header'),
            XlsxWriter::text('Записей', 'header'),
            XlsxWriter::text('Общая сумма, руб.', 'header'),
            XlsxWriter::text('Доход мастера, руб.', 'header'),
        ]);
        foreach ($report['by_status'] as $row) {
            $xlsx->addRow($sheet, [
                XlsxWriter::text($this->statusLabel($row['status'])),
                XlsxWriter::int($row['count']),
                XlsxWriter::money($row['total_price']),
                XlsxWriter::money($row['total_master_income']),
            ]);
        }
        $this->writeEmptyNotice($xlsx, $sheet, $report['by_status']);
    }

    private function writeRecordsSheet(XlsxWriter $xlsx, array $report): void
    {
        $sheet = $xlsx->addSheet('Записи', [8, 12, 9, 22, 34, 16, 18, 18, 14, 18, 20, 40], 1);

        $xlsx->addRow($sheet, [
            XlsxWriter::text('ID', 'header'),
            XlsxWriter::text('Дата', 'header'),
            XlsxWriter::text('Время', 'header'),
            XlsxWriter::text('Клиент', 'header'),
            XlsxWriter::text('Пирсинг', 'header'),
            XlsxWriter::text('Платформа', 'header'),
            XlsxWriter::text('Аккаунт', 'header'),
            XlsxWriter::text('Прайс-период', 'header'),
            XlsxWriter::text('Статус', 'header'),
            XlsxWriter::text('Общая сумма, руб.', 'header'),
            XlsxWriter::text('Доход мастера, руб.', 'header'),
            XlsxWriter::text('Описание', 'header'),
        ]);

        foreach ($report['records'] as $row) {
            $xlsx->addRow($sheet, [
                XlsxWriter::int($row['id']),
                XlsxWriter::date($row['record_date']),
                XlsxWriter::text($row['record_time'] ? substr((string)$row['record_time'], 0, 5) : ''),
                XlsxWriter::text($row['client_name']),
                XlsxWriter::text($row['piercing_types'] ?? ''),
                XlsxWriter::text($row['platform_name']),
                XlsxWriter::text($row['platform_user'] ?? ''),
                XlsxWriter::text($row['period_name'] ?? ''),
                XlsxWriter::text($this->statusLabel($row['status'])),
                XlsxWriter::money($row['total_price']),
                XlsxWriter::money($row['total_master_income']),
                XlsxWriter::text($row['description'] ?? ''),
            ]);
        }

        if (empty($report['records'])) {
            $xlsx->addRow($sheet, [XlsxWriter::text('Нет данных за выбранный период', 'muted')]);
            return;
        }

        // Фильтр только по строкам данных, итог идёт ниже диапазона
        $lastDataRow = $xlsx->nextRow($sheet) - 1;
        $xlsx->setAutofilter($sheet, 'A1:L' . $lastDataRow);

        $xlsx->addRow($sheet, [
            XlsxWriter::text('Итого', 'label'),
            XlsxWriter::blank(), XlsxWriter::blank(), XlsxWriter::blank(),
            XlsxWriter::blank(), XlsxWriter::blank(), XlsxWriter::blank(),
            XlsxWriter::blank(), XlsxWriter::blank(),
            XlsxWriter::money($report['total_price'], true),
            XlsxWriter::money($report['total_master_income'], true),
        ]);
    }

    private function writeExpensesSheet(XlsxWriter $xlsx, array $report): void
    {
        $sheet = $xlsx->addSheet('Расходы', [14, 32, 18, 44], 1);

        $xlsx->addRow($sheet, [
            XlsxWriter::text('Дата', 'header'),
            XlsxWriter::text('Название', 'header'),
            XlsxWriter::text('Сумма, руб.', 'header'),
            XlsxWriter::text('Комментарий', 'header'),
        ]);

        foreach ($report['expenses'] as $row) {
            $xlsx->addRow($sheet, [
                XlsxWriter::date($row['expense_date']),
                XlsxWriter::text($row['item_name']),
                XlsxWriter::money($row['amount']),
                XlsxWriter::text($row['comment'] ?? ''),
            ]);
        }

        if (empty($report['expenses'])) {
            $xlsx->addRow($sheet, [XlsxWriter::text('Нет данных за выбранный период', 'muted')]);
            return;
        }

        $lastDataRow = $xlsx->nextRow($sheet) - 1;
        $xlsx->setAutofilter($sheet, 'A1:D' . $lastDataRow);

        $xlsx->addRow($sheet, [
            XlsxWriter::text('Итого', 'label'),
            XlsxWriter::blank(),
            XlsxWriter::money($report['total_expenses'], true),
        ]);
    }

    // Заголовок раздела на всю ширину его таблицы
    private function writeSection(XlsxWriter $xlsx, int $sheet, string $title, int $width): void
    {
        $cells = [XlsxWriter::text($title, 'section')];
        for ($i = 1; $i < $width; $i++) {
            $cells[] = XlsxWriter::text('', 'section');
        }
        $xlsx->addRow($sheet, $cells);
    }

    private function writeEmptyNotice(XlsxWriter $xlsx, int $sheet, array $rows): void
    {
        if (empty($rows)) {
            $xlsx->addRow($sheet, [XlsxWriter::text('Нет данных', 'muted')]);
        }
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            'all'           => 'Все',
            'active'        => 'Активная',
            'clarification' => 'Уточнение',
            'completed'     => 'Завершена',
            default         => $status,
        };
    }
}
