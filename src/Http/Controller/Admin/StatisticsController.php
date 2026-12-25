<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Forum\NodeRepository;
use Inferno\Http\Controller;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Statistics\Measure;
use Inferno\Statistics\StatisticsRange;
use Inferno\Statistics\StatisticsReport;
use Inferno\User\UserRepository;

/**
 * What the board's days brought: charts of new members, posts and so on
 * over a month up to the whole time, and where the activity was. For every
 * administrator; forums somebody may not see are left out of their list.
 */
#[RouteGroup(prefix: '/admin/statistics', name: 'admin.statistics', middleware: [RequireAdmin::class])]
final class StatisticsController extends Controller
{
    private const int LISTED = 10;

    public function __construct(
        private readonly StatisticsReport $report,
        private readonly NodeRepository $nodes,
        private readonly UserRepository $users,
        private readonly Connection $db,
    ) {
    }

    #[Get('', name: '')]
    public function index(Request $request, Visitor $visitor): Response
    {
        $range = StatisticsRange::tryFrom($request->string('range')) ?? StatisticsRange::Month;
        $report = $this->report->build($range);
        // Over the whole time, the members' and forums' own counters say it, and counting would take long.
        $activity = $range === StatisticsRange::All ? null : $this->report->activity($report['from'], $report['to']);
        $forums = $this->nodes->tree()->visibleTo($visitor->permissions);
        $rows = [];
        foreach ($activity['forums'] ?? [] as $row) {
            $node = $forums->get($row['id']);
            if ($node !== null && count($rows) < self::LISTED) {
                $rows[] = ['forum' => $node, 'posts' => $row['posts'], 'threads' => $row['threads']];
            }
        }
        return $this->render('admin/statistics', [
            'section' => 'statistics',
            'range' => $range,
            'ranges' => StatisticsRange::cases(),
            'report' => $report,
            'forums' => $rows,
            'members' => $activity['members'] ?? [],
            'people' => $this->users->summaries(array_column($activity['members'] ?? [], 'id')),
        ]);
    }

    /** All days there are, for a spreadsheet. */
    #[Get('/export', name: '.export')]
    public function export(): Response
    {
        $columns = array_column(Measure::cases(), 'value');
        $lines = [implode(',', ['date', ...$columns])];
        foreach ($this->db->select('SELECT stat_date, ' . implode(', ', $columns) . ' FROM stats_daily ORDER BY stat_date') as $row) {
            $date = sprintf('%08d', (int) $row['stat_date']);
            $lines[] = implode(',', [
                substr($date, 0, 4) . '-' . substr($date, 4, 2) . '-' . substr($date, 6, 2),
                ...array_map(static fn (string $column): string => (string) (int) $row[$column], $columns),
            ]);
        }
        return new Response(implode("\r\n", $lines) . "\r\n", 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="statistics.csv"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
