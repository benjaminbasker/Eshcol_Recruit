<?php
declare(strict_types=1);

namespace Eshcol\Ats\Controllers;

use Eshcol\Ats\Auth;
use Eshcol\Ats\Http;
use Eshcol\Ats\Services\Reports;

/** Reports (B10, 14 Nov 2026): the owner's only, because they include fees and Claude's cost. */
final class ReportController extends Controller
{
    public function index(): never
    {
        if ((Auth::user()['role'] ?? '') !== 'owner') {
            Http::abort(403, 'Reports are visible to the owner only.');
        }
        $period = isset(Reports::PERIODS[$_GET['period'] ?? '']) ? $_GET['period'] : 'quarter';
        [$from, $to] = Reports::range($period);
        $r = new Reports($this->app);
        $this->view('reports/index', ['title' => 'Reports', 'period' => $period, 'from' => $from, 'to' => $to,
            'funnel' => $r->funnel($from, $to), 'sources' => $r->sources($from, $to), 'fill' => $r->timeToFill($from, $to),
            'claude' => $r->claudeByMonth(), 'claudeRoles' => $r->claudeByRole($from, $to),
            'aiCalls' => \Eshcol\Ats\Services\AiLog::byTask($this->app, $from, $to), 'evidence' => $r->evidence($from, $to),
            'lessonMonth' => \Eshcol\Ats\Services\RuleLessons::lastMonth(),
            'lessons' => (new \Eshcol\Ats\Services\RuleLessons($this->app))->lessons(...\Eshcol\Ats\Services\RuleLessons::lastMonth()),
            'ckFeedback' => (new \Eshcol\Ats\Services\ScreeningChecklist($this->app))->feedbackSummary($from, $to),
            'autoReview' => (new \Eshcol\Ats\Services\AutoReview($this->app))->recent($from, $to), 'reversals' => (new \Eshcol\Ats\Services\AutoReview($this->app))->reversals($from, $to),
            'salaryRejections' => (new \Eshcol\Ats\Services\AutoReview($this->app))->salaryRejections(),
            'autoChanges' => (new \Eshcol\Ats\Services\AutoChanges($this->app))->recent(100), 'autoAnswers' => (new \Eshcol\Ats\Services\AutoAnswers($this->app))->recent(50), 'strangerAnswers' => (new \Eshcol\Ats\Services\StrangerAnswers($this->app))->recent(50),
            'waAuto' => (function () { try { return (new \Eshcol\Ats\Services\WaAutoReply($this->app))->recent(50); } catch (\PDOException) { return []; } })()]);
    }

    /**
     * The audit trail for a date range as a spreadsheet (10 Dec 2026, plan 8.3): who did what and when, for a client's
     * or an auditor's question. Read in pages, so a long range does not hold the whole log in memory.
     */
    public function auditCsv(): never
    {
        if ((Auth::user()['role'] ?? '') !== 'owner') {
            Http::abort(403, 'The audit trail is for the owner only.');
        }
        $d = fn (string $k, string $def) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET[$k] ?? '')) && strtotime((string) $_GET[$k]) ? (string) $_GET[$k] : $def;
        $from = $d('from', date('Y-m-01'));
        $to = $d('to', date('Y-m-d'));
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }
        \Eshcol\Ats\Audit::log('audit_downloaded', 'setting', null, ['from' => $from, 'to' => $to]);
        @set_time_limit(300);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="eshcol-recruit-audit-' . $from . '-to-' . $to . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "﻿"); // so Excel reads the rupee sign and names correctly
        fputcsv($out, ['When', 'Who', 'What', 'On', 'Record', 'Details', 'IP address'], ',', '"', '');
        $users = array_column($this->db->all('SELECT id, name FROM users'), 'name', 'id');
        $last = 0;
        do {
            $rows = $this->db->all('SELECT * FROM audit_log WHERE created_at >= ? AND created_at < ? + INTERVAL 1 DAY AND id > ? ORDER BY id LIMIT 2000', [$from, $to, $last]);
            foreach ($rows as $r) {
                $last = (int) $r['id'];
                fputcsv($out, [$r['created_at'], $r['user_id'] ? ($users[$r['user_id']] ?? 'User ' . $r['user_id']) : 'Recruit (automatic)', str_replace('_', ' ', (string) $r['action']),
                    (string) $r['entity_type'], (string) ($r['entity_id'] ?? ''), (string) ($r['detail'] ?? ''), (string) ($r['ip'] ?? '')], ',', '"', '');
            }
            flush();
        } while (count($rows) === 2000);
        fclose($out);
        exit;
    }

    /** A1-A4 (11 Dec 2026): undo one change Recruit made by itself. Owner only. */
    public function undoChange(int $id): never
    {
        if ((Auth::user()['role'] ?? '') !== 'owner') {
            Http::abort(403, 'Only the owner can undo these.');
        }
        Http::flash('ok', (new \Eshcol\Ats\Services\AutoChanges($this->app))->undo($id, (int) Auth::user()['id']));
        Http::redirect('/reports#changed-by-recruit');
    }
}
