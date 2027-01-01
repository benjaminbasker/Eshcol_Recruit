<?php
/**
 * The one scheduled job. cPanel runs it every 5 minutes; it decides what is due.
 * Your host allows at most 5 cron jobs, so everything shares this single slot.
 *
 *   cPanel > Cron Jobs > Once Per Five Minutes:
 *   /usr/local/bin/php /home/benjaminbasker/eshcol-ats/bin/cron.php
 *
 * Usage locally: php bin/cron.php [--force=task]
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\Backup;
use Eshcol\Ats\Services\Mailer;
use Eshcol\Ats\Services\Retention;

$app = App::boot(cli: true);
$db = $app->db;
@set_time_limit(240);

// Never run two at once (a slow backup must not overlap the next tick).
$lock = fopen($app->storage('cron.lock'), 'c');
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}
$tickStart = microtime(true); // jobs late in the tick size their work to the time left

$force = null;
foreach ($argv as $a) {
    if (str_starts_with($a, '--force=')) {
        $force = substr($a, 8);
    }
}
$log = function (string $msg) use ($app): void {
    $line = '[' . date('Y-m-d H:i:s') . "] $msg\n";
    file_put_contents($app->storage('logs/cron.log'), $line, FILE_APPEND);
    if (PHP_SAPI === 'cli' && stream_isatty(STDOUT)) {
        echo $line;
    }
};
$last = fn (string $task) => $app->setting("cron_last_$task");
$mark = fn (string $task) => $db->run('INSERT INTO settings (k, v) VALUES (?, NOW()) ON DUPLICATE KEY UPDATE v = NOW()', ["cron_last_$task"]);
$dueDaily = fn (string $task, int $hour) => $force === $task || ((int) date('G') >= $hour && substr((string) $last($task), 0, 10) !== date('Y-m-d'));
$dueEvery = fn (string $task, int $minutes) => $force === $task || !$last($task) || strtotime((string) $last($task)) <= time() - $minutes * 60;

// Each task: [is it due?, what it does]. A failure is logged and never stops the others.
$tasks = [
    'backup' => [fn () => $dueDaily('backup', 2), function () use ($app) {
        $f = (new Backup($app))->runDatabase();
        return 'database backup ' . basename($f) . (Backup::remote($app) ? ' (copied off-site)' : ' (local only)');
    }],
    'cv_sync' => [fn () => $dueEvery('cv_sync', 60), function () use ($app) {
        $b = new Backup($app);
        $n = $b->syncCvs(200);
        [$docs, $gone] = $b->syncFiles(200);
        $gone += (new \Eshcol\Ats\Services\Migrator($app))->pending() ? 0 : $b->retryDeletions(); // deleted candidates' CV copies (audit R4)
        return Backup::remote($app) ? "$n CV file(s), $docs document/logo file(s) copied off-site" . ($gone ? ", $gone removed" : '') : 'skipped (off-site copy not set up)';
    }],
    // Waits while a database update is pending, so a message is never lost to a table not yet made.
    // CVs sent on WhatsApp (7 Dec 2026): downloaded from WABridge's link and taken in like an emailed CV.
    'wa_cv_intake' => [fn () => $dueEvery('wa_cv_intake', 5) && !(new \Eshcol\Ats\Services\Migrator($app))->pending() && (new \Eshcol\Ats\Services\WaCvIntake($app))->waiting(),
        fn () => (new \Eshcol\Ats\Services\WaCvIntake($app))->run(10)],
    // Once (Benjamin's go, 7 Dec 2026): the files that came before that, 30 Nov to 7 Dec, taken in without messages.
    'wa_cv_backfill' => [fn () => $app->setting('wa_cv_backfill') !== 'done' && $app->setting('wa_cv_since') !== null && !(new \Eshcol\Ats\Services\Migrator($app))->pending(),
        fn () => (new \Eshcol\Ats\Services\WaCvIntake($app))->backfill(50)],
    'mail_intake' => [fn () => \Eshcol\Ats\Services\MailIntake::enabled($app) && $dueEvery('mail_intake', 5) && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        try {
            $s = (new \Eshcol\Ats\Services\MailIntake($app))->run(25);
            $app->db->run("INSERT INTO settings (k, v) VALUES ('mail_intake_last_error', '') ON DUPLICATE KEY UPDATE v = ''");
            return $s;
        } catch (\Throwable $e) {
            $app->db->run('INSERT INTO settings (k, v) VALUES (\'mail_intake_last_error\', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [date('Y-m-d H:i') . ' ' . mb_substr($e->getMessage(), 0, 300)]);
            throw $e;
        }
    }],
    // Claude reads new CVs (and any re-read in progress) before the thank-you emails go out.
    'ai_read' => [fn () => \Eshcol\Ats\Services\AiReading::enabled($app) && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        $ai = new \Eshcol\Ats\Services\AiReading($app);
        $once = '';
        if ($app->setting('cv_not_before_backfilled') === null && \Eshcol\Ats\Services\FitAssessor::enabled($app)) {
            $once = $ai->backfillNotBefore() . ' CV(s) dated from their current job; ';
            $app->db->run("INSERT INTO settings (k, v) VALUES ('cv_not_before_backfilled', '1') ON DUPLICATE KEY UPDATE v = '1'");
        }
        return $once . $ai->runBatch(40, 120);
    }],
    // People on file twice (1 Jan 2027): put on a list for you, once a day. New CVs are checked as Claude reads them.
    'same_person' => [fn () => ($dueDaily('same_person', 5) || !$last('same_person')) && !(new \Eshcol\Ats\Services\Migrator($app))->pending(),
        fn () => (new \Eshcol\Ats\Services\SamePerson($app))->sweep() . ' pair(s) of profiles to check'],
    // A3 (11 Dec 2026): re-readings that used to wait for approval, and names to fix, applied by themselves (Undo on Reports).
    'cv_corrections' => [fn () => $dueEvery('cv_corrections', 30) && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        return (new \Eshcol\Ats\Services\AiReading($app))->autoApplyWaiting();
    }],
    // Then each newly read CV is categorised for future searches (field, seniority, where they'd work):
    // Claude Haiku, about ₹0.03 each. In trial the new routing is only recorded; switched on, it routes.
    'categorise' => [fn () => \Eshcol\Ats\Services\Categoriser::mode($app) !== 'off' && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app, $tickStart) {
        // 60 seconds while Claude is still reading CVs; up to 150 once the reading queue is empty (a big upload
        // then categorises about twice as fast, at the same cost). Never past ~200 s into the 240 s tick.
        $readingIdle = !(int) $app->db->col("SELECT COUNT(*) FROM cv_ai_reads WHERE status IN ('pending','reading')");
        $left = (int) (200 - (microtime(true) - $tickStart));
        return (new \Eshcol\Ats\Services\Categoriser($app))->runBatch($readingIdle ? 80 : 40, max(15, min($readingIdle ? 150 : 60, $left)));
    }],
    // Completed applications decided by Recruit (5 Dec 2026, audit B1): nothing flagged → approved, a hard rule failed →
    // Not suitable with the reason; points to check stay for you.
    'auto_review' => [fn () => $dueEvery('auto_review', 15) && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        $line = (new \Eshcol\Ats\Services\AutoReview($app))->run(300);
        // C3: people ready for an interview round are invited as soon as the position has the client's times.
        $inv = (new \Eshcol\Ats\Services\AutoHousekeeping($app))->interviewInvites();
        // Recommended by Recruit (31 Dec 2026): the best people on each open position, kept up to date.
        $rec = (new \Eshcol\Ats\Services\RecruitShortlist($app))->run();
        return implode('; ', array_filter([$line, $rec, $inv]));
    }],
    // The routine steps Recruit does by itself (5 Dec 2026, audit B2-B10). Messages only 9 am to 7 pm.
    'auto_steps' => [fn () => $dueEvery('auto_steps', 60) && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        $h = new \Eshcol\Ats\Services\AutoHousekeeping($app);
        $lines = array_filter([$h->askDatabaseAdds(), $h->whatsAppDetailsReminders(), $h->interviewPickReminders(), $h->heldEmails(), $h->removals(), $h->retention(),
            \Eshcol\Ats\Services\FitAssessor::enabled($app) ? $h->retryDeclined() : '']);
        return implode('; ', $lines);
    }],
    // New emails and mobiles candidates gave: saved by themselves unless another person already has them (5 Dec 2026).
    'contact_changes' => [fn () => !(new \Eshcol\Ats\Services\Migrator($app))->pending() && (bool) $app->db->col("SELECT 1 FROM candidates WHERE pending_contact IS NOT NULL AND pending_contact NOT LIKE '%\"clash\"%' LIMIT 1"), function () use ($app) {
        $n = (new \Eshcol\Ats\Services\Questionnaires($app))->autoAcceptContacts();
        return "$n new email(s) or mobile(s) saved";
    }],
    // Matching words for new requirements (5 Dec 2026; wider since 30 Dec 2026): Claude writes how CVs say each must-have
    // and nice-to-have, each word is checked on CVs from other fields, and plain code then matches every CV against them.
    // Positions are scored again afterwards. One position a run.
    'requirement_words' => [fn () => \Eshcol\Ats\Services\CvReader::available($app) && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        return (new \Eshcol\Ats\Services\RequirementTerms($app))->runMissing(1);
    }],
    // Words learnt from Claude's own readings (30 Dec 2026): it proved a must-have from a CV and the words missed it.
    'requirement_learn' => [fn () => $dueEvery('requirement_learn', 30) && \Eshcol\Ats\Services\CvReader::available($app) && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        return (new \Eshcol\Ats\Services\RequirementTerms($app))->learnDue();
    }],
    // Facts for candidates (12 Dec 2026): Claude reads each open position's job description once (again when it
    // changes) and fills what a candidate may be told; each fill on Reports › Changed by Recruit with an Undo.
    'candidate_facts' => [fn () => $dueEvery('candidate_facts', 15) && \Eshcol\Ats\Services\CvReader::available($app) && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        return (new \Eshcol\Ats\Services\CandidateFacts($app))->runMissing(3);
    }],
    // The scoring rules of 7 Dec 2026, then 9 Dec 2026 (matching words alone count "partly"; no critical weighting):
    // every stored Claude assessment scored again once, free, with no Claude call.
    // Positions already filled before 9 Dec 2026: the people left on them move on once (another open position that
    // suits them, else Future requirement), as a newly filled position now does by itself. No message goes.
    'filled_moves' => [fn () => $app->setting('filled_moves_done') === null && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        $app->db->run("INSERT INTO settings (k, v) VALUES ('filled_moves_done', NOW()) ON DUPLICATE KEY UPDATE v = NOW()");
        return (new \Eshcol\Ats\Services\FutureMoves($app))->filledBefore();
    }],
    'fit_rescore' => [fn () => $app->setting('fit_rescored') !== '2026-12-09' && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        [$n, $changed] = (new \Eshcol\Ats\Services\FitAssessor($app))->rescoreAll();
        $app->db->run("INSERT INTO settings (k, v) VALUES ('fit_rescored', '2026-12-09') ON DUPLICATE KEY UPDATE v = VALUES(v)");
        return "$n Claude assessments scored again, $changed changed";
    }],
    // One list (7 Dec 2026): Claude now checks the must-haves. Benjamin: re-assess only Trainee Technicians (269), once,
    // in the half-price batch. Accounts Executive (354) already used its must-haves; 267, 1 and 2 keep their old scores.
    'fit_reassess_one_list' => [fn () => $app->setting('fit_reassess_one_list') !== 'done' && !(new \Eshcol\Ats\Services\Migrator($app))->pending()
        && \Eshcol\Ats\Services\FitAssessor::enabled($app), function () use ($app) {
        $done = [];
        foreach ([269] as $roleId) {
            if ($app->db->col("SELECT 1 FROM roles WHERE id = ? AND status IN ('open','on_hold')", [$roleId])) {
                $q = (new \Eshcol\Ats\Services\FitAssessor($app))->queueRole($roleId, true);
                $done[] = "position $roleId: {$q['queued']} queued";
            }
        }
        $app->db->run("INSERT INTO settings (k, v) VALUES ('fit_reassess_one_list', 'done') ON DUPLICATE KEY UPDATE v = VALUES(v)");
        return 'one list: ' . ($done ? implode('; ', $done) : 'nothing to re-assess');
    }],
    // The skills inventory for every field open positions are in (5 Dec 2026): official NQR files + our own CVs,
    // every wording checked against our CVs. Fields never built, or with 100 more CVs since; two a night.
    'field_inventory' => [fn () => $dueDaily('field_inventory', 1) && \Eshcol\Ats\Services\CvReader::available($app) && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        return (new \Eshcol\Ats\Services\FieldInventory($app))->runDue(2);
    }],
    // The localities of India (11 Dec 2026): when the list in the zip is new, loaded a chunk a run, then swapped in.
    'localities' => [fn () => $dueEvery('localities', 5) && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        return (new \Eshcol\Ats\Services\Localities($app))->loadDue();
    }],
    // Road distances (10 Dec 2026): Google is asked for waiting pairs every 10 minutes, up to the daily limit.
    'road_distances' => [fn () => $dueEvery('road_distances', 10) && !(new \Eshcol\Ats\Services\Migrator($app))->pending() && \Eshcol\Ats\Services\RoadDistances::enabled($app), function () use ($app, $dueDaily, $mark) {
        $R = new \Eshcol\Ats\Services\RoadDistances($app);
        $queued = 0;
        if ($dueDaily('road_queue', 4)) { // once a day: everyone on open positions joins the waiting list
            $queued = $R->queueOpenPositions();
            $mark('road_queue');
        }
        return trim($R->run(50) . ($queued ? " ($queued new pairs waiting)" : ''));
    }],
    // Red list review (plan 2.3, 10 Dec 2026): marks older than 12 months, not permanent, are lifted; logged.
    'red_list_review' => [fn () => $dueDaily('red_list_review', 5) && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        $n = (new \Eshcol\Ats\Services\RedList($app))->reviewDue();
        return "$n red list mark(s) reviewed and lifted";
    }],
    // Plan 2.1 (11 Dec 2026): the close-out email, 3 days after Recruit's rules took someone off and nowhere else
    // suited them. Hourly, 10 am to 6 pm, so it never arrives at night.
    'closeouts' => [fn () => $dueEvery('closeouts', 60) && (int) date('G') >= 10 && (int) date('G') < 18 && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        return (new \Eshcol\Ats\Services\CloseOuts($app))->sendDue();
    }],
    // A9 (11 Dec 2026): simple candidate questions answered by Claude every 10 minutes, 8 am to 9 pm (a message
    // that comes at night waits for the morning). Anything it isn't sure of stays for Benjamin.
    'auto_answers' => [fn () => $dueEvery('auto_answers', 10) && (int) date('G') >= 8 && (int) date('G') < 21 && !(new \Eshcol\Ats\Services\Migrator($app))->pending()
            && \Eshcol\Ats\Services\AutoAnswers::enabled($app), function () use ($app) {
        // Stage 3 (12 Dec 2026): numbers not in Recruit too (job seeker, company, supplier), sharing the daily ceiling.
        $out = (new \Eshcol\Ats\Services\AutoAnswers($app))->run();
        $more = \Eshcol\Ats\Services\StrangerAnswers::enabled($app) ? (new \Eshcol\Ats\Services\StrangerAnswers($app))->run() : '';
        return trim($out . ($out !== '' && $more !== '' ? '; ' : '') . $more);
    }],
    // Stage 4 (12 Dec 2026): the trial of Claude's answers on past messages, a batch every 3 minutes until done. Sends nothing.
    'answer_trial' => [fn () => $dueEvery('answer_trial', 3) && !(new \Eshcol\Ats\Services\Migrator($app))->pending()
            && ($r = (new \Eshcol\Ats\Services\AnswerTrial($app))->latest()) && $r['finished_at'] === null, function () use ($app) {
        return (new \Eshcol\Ats\Services\AnswerTrial($app))->process();
    }],
    // A4 (11 Dec 2026): Monday 6 am, small screening-rule changes your own decisions point to (3+ people on one
    // position in 30 days, a change of 20% at most), each with an Undo on Reports and a line on My day.
    'rule_changes' => [fn () => date('N') === '1' && $dueDaily('rule_changes', 6) && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        return (new \Eshcol\Ats\Services\RuleLessons($app))->autoApply();
    }],
    // People held for a client's draft position (6 Dec 2026): experienced trainees turned down on the freshers' 269
    // are put on the draft 270 by its own rules, at 6 am. Nobody is messaged.
    'draft_holds' => [fn () => $dueDaily('draft_holds', 6) && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        return (new \Eshcol\Ats\Services\FunctionRouting($app))->holdForDrafts();
    }],
    // The local copy of the NQR catalogue (update 096, 5 Dec 2026): every sector and qualification name, read a few
    // sectors a run (about 5 s each) until all are in, then again once a month. Never more than a minute of a run.
    'nqr_catalogue' => [fn () => $dueEvery('nqr_catalogue', 10) && !(new \Eshcol\Ats\Services\Migrator($app))->pending() && (new \Eshcol\Ats\Services\FieldInventory($app))->catalogueDue(), function () use ($app, $tickStart) {
        $left = (int) (200 - (microtime(true) - $tickStart));
        return $left < 20 ? '' : (new \Eshcol\Ats\Services\FieldInventory($app))->refreshCatalogue(min(60, $left));
    }],
    // Is each application the same kind of work as its position? (Claude Haiku, the whole CV against the whole job description; 27 Nov 2026)
    'suitability' => [fn () => \Eshcol\Ats\Services\SuitabilityCheck::mode($app) !== 'off' && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        return (new \Eshcol\Ats\Services\SuitabilityCheck($app))->runBatch(40, 60);
    }],
    // Old CVs uploaded with "Ask them first": sorted by the kind of hiring they have done (Claude Haiku; 30 Dec 2026).
    'ask_first' => [fn () => !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        return (new \Eshcol\Ats\Services\Interest($app))->sortBatch(60, 60);
    }],
    // Once: scores on positions that ask for "any graduate" worked out again (30 Dec 2026). Free.
    'graduate_rescore' => [fn () => $app->setting('graduate_rescored') === null && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        $app->db->run("INSERT INTO settings (k, v) VALUES ('graduate_rescored', NOW()) ON DUPLICATE KEY UPDATE v = NOW()");
        $imp = new \Eshcol\Ats\Services\CandidateImporter($app);
        $n = 0;
        foreach ($app->db->all("SELECT DISTINCT c.role_id FROM role_criteria c JOIN roles r ON r.id = c.role_id WHERE c.kind = 'qualification' AND r.is_pool = 0 AND r.status IN ('open','on_hold','draft') AND c.value REGEXP 'graduat|degree|bachelor'") as $r) {
            foreach ($app->db->all('SELECT id FROM applications WHERE role_id = ?', [$r['role_id']]) as $a) {
                $imp->scoreApplication((int) $a['id']);
                $n++;
            }
        }
        return "$n score(s) worked out again (any graduate)";
    }],
    // Then Claude assesses the candidates the free check found relevant to their roles:
    // in half-price batches (results within the hour, usually), or one by one when batches are off.
    'fit' => [fn () => \Eshcol\Ats\Services\FitAssessor::enabled($app) && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        $fit = new \Eshcol\Ats\Services\FitAssessor($app);
        // The fair check of the top 10 (analyser 7) always goes in a half-price batch, whatever the setting.
        $fair = new \Eshcol\Ats\Services\FairCheck($app);
        $fairDone = \Eshcol\Ats\Services\Agreement::extrasOn($app) ? implode('; ', array_filter([$fair->collect(), $fair->submit()])) : '';
        if (!$fit->batchOn()) {
            return implode('; ', array_filter([$fit->runBatch(25, 90), $fairDone]));
        }
        return implode('; ', array_filter([$fit->collectBatches(), $fit->submitBatch(100), $fairDone]));
    }],
    // Withdrew = out of the database (Benjamin, 15 Dec 2026): deleted 7 days after, so a wrong click can be undone.
    'withdrew_removal' => [fn () => $dueDaily('withdrew_removal', 3), function () use ($app) {
        $n = (new \Eshcol\Ats\Services\BestFit($app))->removeWithdrawn();
        return $n ? "$n person(s) who withdrew deleted" : '';
    }],
    // Once, after update 118 (15 Dec 2026): one active position per client, the best fit; the others become backups.
    'best_fit_20261215' => [fn () => $app->setting('best_fit_sorted_20261215') === null && !(new \Eshcol\Ats\Services\Migrator($app))->pending()
        && \Eshcol\Ats\Services\Stages::id($app, \Eshcol\Ats\Services\Stages::BACKUP) !== null, function () use ($app) {
        $app->db->run("INSERT INTO settings (k, v) VALUES ('best_fit_sorted_20261215', NOW()) ON DUPLICATE KEY UPDATE v = NOW()");
        $owner = (int) $app->db->col("SELECT id FROM users WHERE role = 'owner' ORDER BY id LIMIT 1");
        $n = $owner ? (new \Eshcol\Ats\Services\BestFit($app))->sortEveryone($owner) : 0;
        return "$n person(s) sorted to one active position per client";
    }],
    // Once (15 Dec 2026): HINE people Recruit's rules closed are judged again by today's rules; who passes comes back.
    'hine_recheck_20261215' => [fn () => $app->setting('hine_recheck_20261215') === null && !(new \Eshcol\Ats\Services\Migrator($app))->pending()
        && $app->setting('best_fit_sorted_20261215') !== null, function () use ($app) {
        $app->db->run("INSERT INTO settings (k, v) VALUES ('hine_recheck_20261215', NOW()) ON DUPLICATE KEY UPDATE v = NOW()");
        $owner = (int) $app->db->col("SELECT id FROM users WHERE role = 'owner' ORDER BY id LIMIT 1");
        $out = [];
        foreach ($app->db->all("SELECT id FROM clients WHERE name LIKE 'HINE%'") as $c) {
            [$back, $seen] = (new \Eshcol\Ats\Services\BestFit($app))->recheckClient((int) $c['id'], $owner);
            $out[] = "$back of $seen brought back";
        }
        return 'HINE re-check: ' . (implode('; ', $out) ?: 'no HINE client');
    }],
    // Once (15 Dec 2026, Benjamin): EG-1682 is a B.E. Mechanical; Claude assesses him again for HIN-0270 (half price, next batch).
    'reassess_1682_20261215' => [fn () => $app->setting('reassess_1682_20261215') === null && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        $app->db->run("INSERT INTO settings (k, v) VALUES ('reassess_1682_20261215', NOW()) ON DUPLICATE KEY UPDATE v = NOW()");
        $aid = (int) $app->db->col('SELECT id FROM applications WHERE candidate_id = 1682 AND role_id = 270');
        if (!$aid) {
            return 'EG-1682 is not on HIN-0270: nothing to assess';
        }
        $why = (new \Eshcol\Ats\Services\FitAssessor($app))->queue($aid, true);
        return $why === '' ? 'EG-1682 queued for Claude on HIN-0270' : "EG-1682 not queued: $why";
    }],
    'retention' => [fn () => $dueDaily('retention', 3), function () use ($app) {
        $n = (new Retention($app))->dueCount();
        $app->db->run('INSERT INTO settings (k, v) VALUES (\'retention_due\', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [(string) $n]);
        return "$n candidate(s) due for review";
    }],
    'mail' => [fn () => true, function () use ($app) {
        // Every tick: send what is due, within today's ceiling (once the email update is applied).
        if ((new \Eshcol\Ats\Services\Migrator($app))->pending()) {
            return '';
        }
        return (new Mailer($app))->processQueue();
    }],
    'cv_requests' => [fn () => $dueEvery('cv_requests', 15) && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        // "Share your updated CV": reminders, then new emails, within 175 a day, 9 am to 7 pm.
        return (new \Eshcol\Ats\Services\CvRequests($app))->tick();
    }],
    'questionnaires' => [fn () => $dueEvery('questionnaires', 60), function () use ($app) {
        if ((new \Eshcol\Ats\Services\Migrator($app))->pending()) {
            return '';
        }
        // One reminder after a few days; links expire after two weeks.
        return (new \Eshcol\Ats\Services\Questionnaires($app))->housekeeping();
    }],
    'digest' => [fn () => $force === 'digest' || (date('N') === '1' && (int) date('G') >= 8 && substr((string) $last('digest'), 0, 10) !== date('Y-m-d')), function () use ($app) {
        if ((new \Eshcol\Ats\Services\Migrator($app))->pending() || $app->setting('digest_enabled', '1') !== '1') {
            return '';
        }
        // The Monday summary to the owners.
        return 'weekly summary queued for ' . (new \Eshcol\Ats\Services\Digest($app))->send() . ' owner(s)';
    }],
    // The 6 pm email to each client with the interviews booked that day (17 Nov 2026).
    'client_digest' => [fn () => $dueDaily('client_digest', \Eshcol\Ats\Services\Interviews::DIGEST_HOUR) && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        return (new \Eshcol\Ats\Services\Interviews($app))->clientDigest();
    }],
    'interviews' => [fn () => true, function () use ($app) {
        if ((new \Eshcol\Ats\Services\Migrator($app))->pending()) {
            return '';
        }
        // The reminder before each interview (4 hours by default).
        return (new \Eshcol\Ats\Services\Interviews($app))->reminders();
    }],
    // Once, after update 026: LinkedIn profiles for the CVs already on file (free).
    'linkedin_backfill' => [fn () => $app->setting('linkedin_backfilled') === null && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        $n = (new \Eshcol\Ats\Services\CandidateImporter($app))->backfillLinkedin();
        $app->db->run("INSERT INTO settings (k, v) VALUES ('linkedin_backfilled', NOW()) ON DUPLICATE KEY UPDATE v = NOW()");
        return "$n LinkedIn profile(s) found in CVs already on file";
    }],
    // Once, after the scoring change of 10 Nov 2026 (experience rises through the band; the qualification
    // ladder in the free score): every score worked out again. Free: Claude's stored answers are re-added.
    'rescore_20261110' => [fn () => $app->setting('rescored_20261110') === null && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        $app->db->run("INSERT INTO settings (k, v) VALUES ('rescored_20261110', NOW()) ON DUPLICATE KEY UPDATE v = NOW()");
        $imp = new \Eshcol\Ats\Services\CandidateImporter($app);
        $n = 0;
        foreach ($app->db->all('SELECT id FROM applications') as $a) {
            $imp->scoreApplication((int) $a['id']);
            $n++;
        }
        [$c, $ch] = (new \Eshcol\Ats\Services\FitAssessor($app))->rescoreAll();
        \Eshcol\Ats\Audit::log('rescored', null, null, ['free' => $n, 'claude' => $c, 'claude_changed' => $ch]);
        return "$n free score(s) and $c Claude assessment(s) worked out again ($ch changed)";
    }],
    // Once, after the recency rule of 10 Nov 2026 (requirements met only in older jobs: ¾ points).
    // Free: Claude's stored answers are re-added.
    'rescore_20261111' => [fn () => $app->setting('rescored_20261110') !== null && $app->setting('rescored_20261111') === null && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        $app->db->run("INSERT INTO settings (k, v) VALUES ('rescored_20261111', NOW()) ON DUPLICATE KEY UPDATE v = NOW()");
        [$c, $ch] = (new \Eshcol\Ats\Services\FitAssessor($app))->rescoreAll();
        \Eshcol\Ats\Audit::log('rescored', null, null, ['claude' => $c, 'claude_changed' => $ch, 'why' => 'recency']);
        return "$c Claude assessment(s) worked out again for recency ($ch changed)";
    }],
    // Once (15 Dec 2026): HINE freshers' position B.E. 0 to 2 years, Diploma 3 to 5 (meets the experienced one, no gap).
    'hine_freshers_windows_20261215' => [fn () => $app->setting('hine_freshers_windows_20261215') === null, function () use ($app) {
        $app->db->run("INSERT INTO settings (k, v) VALUES ('hine_freshers_windows_20261215', NOW()) ON DUPLICATE KEY UPDATE v = NOW()");
        $id = (new \Eshcol\Ats\Services\PositionCopy($app))->hineFreshersWindows();
        return $id ? "Trainee Technicians (Freshers) #$id: B.E. 0 to 2 years, Diploma 3 to 5 years; its candidates scored and checked again" : 'no open freshers position';
    }],
    // Once (15 Dec 2026): salaries saved under 1 LPA were monthly pay typed in lakhs ("0.2" for ₹20,000 a month): times 12,
    // each change logged with the old figure (Sarpudin S showed 0.2 LPA).
    'salary_monthly_20261215' => [fn () => $app->setting('salary_monthly_20261215') === null, function () use ($app) {
        $app->db->run("INSERT INTO settings (k, v) VALUES ('salary_monthly_20261215', NOW()) ON DUPLICATE KEY UPDATE v = NOW()");
        $imp = new \Eshcol\Ats\Services\CandidateImporter($app);
        $n = 0;
        foreach ($app->db->all('SELECT id, ctc_current_lpa, ctc_expected_lpa, ctc_min_lpa FROM candidates
            WHERE (ctc_current_lpa > 0 AND ctc_current_lpa < 1) OR (ctc_expected_lpa > 0 AND ctc_expected_lpa < 1) OR (ctc_min_lpa > 0 AND ctc_min_lpa < 1)') as $c) {
            $set = [];
            foreach (['ctc_current_lpa', 'ctc_expected_lpa', 'ctc_min_lpa'] as $k) {
                if ($c[$k] !== null && (float) $c[$k] > 0 && (float) $c[$k] < 1) {
                    $set[$k] = round((float) $c[$k] * 12, 2);
                }
            }
            $app->db->update('candidates', $set, (int) $c['id']);
            \Eshcol\Ats\Audit::log('salary_monthly_fixed', 'candidate', (int) $c['id'], ['was' => array_intersect_key($c, $set), 'now' => $set]);
            foreach ($app->db->all('SELECT id FROM applications WHERE candidate_id = ?', [(int) $c['id']]) as $a) {
                $imp->scoreApplication((int) $a['id']);
            }
            $n++;
        }
        return "$n candidate(s): salary under 1 LPA read as monthly and put right";
    }],
    // Once (28 Dec 2026): an engineer's trainee and apprentice jobs count as experience. Every candidate's figure from a CV
    // reading is worked out again, then every score. Figures the candidate gave or Benjamin confirmed are not touched.
    'trainee_experience_20261228' => [fn () => $app->setting('trainee_experience_20261228') === null && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        $app->db->run("INSERT INTO settings (k, v) VALUES ('trainee_experience_20261228', NOW()) ON DUPLICATE KEY UPDATE v = NOW()");
        $x = (new \Eshcol\Ats\Services\AiReading($app))->experienceFromHistory();
        $imp = new \Eshcol\Ats\Services\CandidateImporter($app);
        $n = 0;
        foreach ($app->db->all('SELECT id FROM applications') as $a) {
            $imp->scoreApplication((int) $a['id']);
            $n++;
        }
        \Eshcol\Ats\Audit::log('rescored', null, null, ['free' => $n, 'experience_changed' => $x, 'why' => 'trainee and apprentice jobs count for engineers']);
        return "$x experience figure(s) now count trainee and apprentice jobs; $n score(s) worked out again";
    }],
    // Once (29 Dec 2026), after the trainee figures above: HINE's two trainee positions take their new experience ranges.
    'hine_windows_20261229' => [fn () => $app->setting('hine_windows_20261229') === null && $app->setting('trainee_experience_20261228') !== null, function () use ($app) {
        $app->db->run("INSERT INTO settings (k, v) VALUES ('hine_windows_20261229', NOW()) ON DUPLICATE KEY UPDATE v = NOW()");
        [$ids, $back] = (new \Eshcol\Ats\Services\PositionCopy($app))->hineWindows20261229();
        return $ids ? 'Trainee Technicians #' . implode(', #', $ids) . ": new experience ranges; candidates scored and sorted again, $back brought back" : 'no open trainee positions';
    }],
    // Once, after update 117 (15 Dec 2026): experience from the work history where every job has dates, then every
    // score worked out again with each position's own measures (qualification windows, any-one must-haves, region-wide location).
    'rescore_20261215' => [fn () => $app->setting('rescored_20261215') === null && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        $app->db->run("INSERT INTO settings (k, v) VALUES ('rescored_20261215', NOW()) ON DUPLICATE KEY UPDATE v = NOW()");
        $x = (new \Eshcol\Ats\Services\AiReading($app))->experienceFromHistory();
        // HINE's experienced trainee position beside the freshers' one (Benjamin, 15 Dec 2026).
        $hineExp = (new \Eshcol\Ats\Services\PositionCopy($app))->hineExperienced();
        $imp = new \Eshcol\Ats\Services\CandidateImporter($app);
        $n = 0;
        foreach ($app->db->all('SELECT id FROM applications') as $a) {
            $imp->scoreApplication((int) $a['id']);
            $n++;
        }
        \Eshcol\Ats\Audit::log('rescored', null, null, ['free' => $n, 'experience_changed' => $x, 'hine_experienced' => $hineExp, 'why' => 'position measures 15 Dec']);
        return "$x experience figure(s) taken from the work history; " . ($hineExp ? "Trainee Technicians (Experienced) opened (#$hineExp); " : '') . "$n score(s) worked out again";
    }],
    // Once, after update 116 (14 Dec 2026): what the role needs is full qualification marks, more study a reward on top,
    // and experience below the band on one smooth line. Every score worked out again. Free: Claude's stored answers are re-added.
    'rescore_20261214' => [fn () => $app->setting('rescored_20261214') === null && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        $app->db->run("INSERT INTO settings (k, v) VALUES ('rescored_20261214', NOW()) ON DUPLICATE KEY UPDATE v = NOW()");
        $imp = new \Eshcol\Ats\Services\CandidateImporter($app);
        $n = 0;
        foreach ($app->db->all('SELECT id FROM applications') as $a) {
            $imp->scoreApplication((int) $a['id']);
            $n++;
        }
        [$c, $ch] = (new \Eshcol\Ats\Services\FitAssessor($app))->rescoreAll();
        \Eshcol\Ats\Audit::log('rescored', null, null, ['free' => $n, 'claude' => $c, 'claude_changed' => $ch, 'why' => 'qualification reward, smooth experience']);
        return "$n free score(s) and $c Claude assessment(s) worked out again ($ch changed)";
    }],
    // A1 + A2 (11 Dec 2026): new words used by 3+ CVs join the dictionary by themselves; each open position gets Claude's
    // other wordings for its must-haves, added by themselves (one position an hour, about ₹1 each). Undo on Reports.
    'auto_words' => [fn () => $dueEvery('auto_words', 60) && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        $t = new \Eshcol\Ats\Services\NewTerms($app);
        $lines = [$t->autoAdd()];
        if (\Eshcol\Ats\Services\CvReader::available($app)) {
            try {
                $lines[] = $t->wordingsDue();
            } catch (\Throwable $e) {
                \Eshcol\Ats\App::logErrorHourly('other wordings', $e);
            }
        }
        return implode('; ', array_filter($lines));
    }],
    // Once, after update 034: the words in CVs Claude has already read that the dictionary doesn't know (free).
    'new_terms_backfill' => [fn () => $app->setting('new_terms_backfilled') === null && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        $n = (new \Eshcol\Ats\Services\NewTerms($app))->backfill();
        // Marked done only once it has worked, so a failure is tried again on the next run.
        $app->db->run("INSERT INTO settings (k, v) VALUES ('new_terms_backfilled', NOW()) ON DUPLICATE KEY UPDATE v = NOW()");
        $w = (int) $app->db->col("SELECT COUNT(*) FROM dictionary_suggestions WHERE status = 'new'");
        return "$n CV reading(s) checked for new words; $w waiting in Settings › New words";
    }],
    // Once, after the recency rule was taken out again (10 Nov 2026, Benjamin): full credit whenever the
    // experience was. Free: Claude's stored answers are re-added.
    'rescore_20261112' => [fn () => $app->setting('rescored_20261111') !== null && $app->setting('rescored_20261112') === null && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        $app->db->run("INSERT INTO settings (k, v) VALUES ('rescored_20261112', NOW()) ON DUPLICATE KEY UPDATE v = NOW()");
        [$c, $ch] = (new \Eshcol\Ats\Services\FitAssessor($app))->rescoreAll();
        \Eshcol\Ats\Audit::log('rescored', null, null, ['claude' => $c, 'claude_changed' => $ch, 'why' => 'recency removed']);
        return "$c Claude assessment(s) worked out again without the recency rule ($ch changed)";
    }],
    // Once, after update 027: where candidates already on file came from (free).
    'channel_backfill' => [fn () => $app->setting('channels_backfilled') === null && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        $n = (new \Eshcol\Ats\Services\CandidateImporter($app))->backfillChannels();
        $app->db->run("INSERT INTO settings (k, v) VALUES ('channels_backfilled', NOW()) ON DUPLICATE KEY UPDATE v = NOW()");
        return "source found for $n candidate(s) already on file";
    }],
    'cleanup' => [fn () => $dueEvery('cleanup', 60), function () use ($app) {
        $n = 0;
        foreach (glob($app->storage('uploads-tmp/*')) ?: [] as $f) {
            if (is_file($f) && filemtime($f) < time() - 3600 && @unlink($f)) {
                $n++;
            }
        }
        $n += \Eshcol\Ats\Services\ReadGuard::prune($app); // marks of files that stopped the reader, after 30 days
        $app->db->run('DELETE FROM auth_throttle WHERE window_start < NOW() - INTERVAL 1 DAY');
        (new \Eshcol\Ats\Services\DayHidden($app))->prune(); // My day sections put away on earlier days (29 Nov 2026)
        return "$n temporary file(s) removed";
    }],
    // The morning sweep (23 Nov 2026): "Add all relevant" for each position that has it on, so an application whose
    // email named no position is still found. Claude's assessments follow in the fit task.
    // Every hour from 7 am to 9 pm on every open position (5 Dec 2026), not once a morning on the ticked ones.
    'db_sweep' => [fn () => ($force === 'db_sweep' || ((int) date('G') >= \Eshcol\Ats\Services\DatabaseSweep::HOUR && (int) date('G') <= \Eshcol\Ats\Services\DatabaseSweep::LAST_HOUR
            && substr((string) $last('db_sweep'), 0, 13) !== date('Y-m-d H'))) && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        $uid = (int) $app->db->col("SELECT id FROM users WHERE role = 'owner' AND is_active = 1 ORDER BY id LIMIT 1");
        return $uid ? (new \Eshcol\Ats\Services\DatabaseSweep($app))->runDaily($uid) : 'no owner to add them as';
    }],
    // WhatsApp to candidates (28 Nov 2026): send what is due, then ask WABridge how the last few days' messages fared.
    'wabridge' => [fn () => !(new \Eshcol\Ats\Services\Migrator($app))->pending() && (bool) $app->db->col("SELECT 1 FROM whatsapp_queue WHERE (status = 'queued' AND not_before <= NOW())
        OR (status = 'sent' AND (dlr_status IS NULL OR dlr_status IN ('sent','accepted','submitted')) AND sent_at >= NOW() - INTERVAL 3 DAY) LIMIT 1"), function () use ($app) {
        $W = new \Eshcol\Ats\Services\WaBridge($app);
        return trim($W->processQueue(40) . ' ' . $W->pollDelivery(60));
    }],
    // WhatsApp the evening before someone joins (joining_reminder).
    'wa_joining' => [fn () => $dueDaily('wa_joining', 18) && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        return (new \Eshcol\Ats\Services\WaMessages($app))->joiningReminders();
    }],
    // Reading back from the HRMS (28 Nov 2026): its statutory rates and the people leaving, once each morning.
    // Km on every position (30 Nov 2026): put new candidates' areas on the map, from OpenStreetMap, at night.
    'place_points' => [fn () => $dueDaily('place_points', \Eshcol\Ats\Services\PlacePoints::HOUR) && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        return (new \Eshcol\Ats\Services\PlacePoints($app))->run();
    }],
    // The joining-day email (1 Dec 2026): by date, each morning, never when a date is typed.
    // The Trainee Technicians full-details email (21 Dec 2026), once to each person who passed screening, 8 am to 8 pm.
    'trainee_details' => [fn () => $dueEvery('trainee_details', 10) && (int) date('G') >= 8 && (int) date('G') < 20 && !(new \Eshcol\Ats\Services\Migrator($app))->pending()
            && \Eshcol\Ats\Services\TraineeDetailsEmail::enabled($app), function () use ($app) {
        return (new \Eshcol\Ats\Services\TraineeDetailsEmail($app))->run();
    }],
    'joining_day' => [fn () => $dueDaily('joining_day', \Eshcol\Ats\Services\JoiningDay::HOUR) && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        return (new \Eshcol\Ats\Services\JoiningDay($app))->run();
    }],
    'hrms_feeds' => [fn () => $dueDaily('hrms_feeds', 6) && !(new \Eshcol\Ats\Services\Migrator($app))->pending(), function () use ($app) {
        return (new \Eshcol\Ats\Services\HrmsLink($app))->fetchFeeds();
    }],
    'audit_trim' => [fn () => $dueDaily('audit_trim', 4), function () use ($app) {
        // The activity log is kept for two years (India's rules ask for at least one).
        $n = $app->db->run('DELETE FROM audit_log WHERE created_at < NOW() - INTERVAL 2 YEAR')->rowCount();
        return "$n activity log entries older than 2 years removed";
    }],
];

// Emails go before the slow work (reading CVs, Claude), so a long reading never delays them (audit F8, 14 Nov 2026).
// Every run is recorded for Settings › System › Scheduled jobs (B8, 14 Nov 2026), once the table exists.
$runs = !(new \Eshcol\Ats\Services\Migrator($app))->pending();
// A task that stopped the last run dead (out of memory or time) is recorded, and goes last this time (audit H1, 24 Dec 2026).
$health = new \Eshcol\Ats\Services\JobsHealth($app);
$stopped = $health->recordStopped($runs);
$stopped !== null && $log("$stopped STOPPED the last run without finishing; it goes last this time");
$tasks = \Eshcol\Ats\Services\JobsHealth::order($tasks, $stopped);
foreach ($tasks as $name => [$isDue, $run]) {
    if (!$isDue()) {
        continue;
    }
    $t0 = microtime(true);
    $started = date('Y-m-d H:i:s');
    $health->starting($name);
    try {
        $out = (string) $run();
        if ($out !== '') {
            $log("$name: $out");
        }
        $mark($name);
        $runs && $db->run('INSERT INTO job_runs (task, started_at, seconds, ok, message) VALUES (?, ?, ?, 1, ?)', [$name, $started, round(microtime(true) - $t0, 2), $out !== '' ? mb_substr($out, 0, 500) : null]);
    } catch (Throwable $e) {
        $log("$name FAILED: " . $e->getMessage());
        $db->run('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', ["cron_error_$name", date('Y-m-d H:i:s') . ' ' . mb_substr($e->getMessage(), 0, 200)]);
        $runs && $db->run('INSERT INTO job_runs (task, started_at, seconds, ok, message) VALUES (?, ?, ?, 0, ?)', [$name, $started, round(microtime(true) - $t0, 2), mb_substr($e->getMessage(), 0, 500)]);
    }
}
$health->finished();
$runs && $db->run('DELETE FROM job_runs WHERE started_at < NOW() - INTERVAL 14 DAY');
$db->run('INSERT INTO settings (k, v) VALUES (\'cron_heartbeat\', NOW()) ON DUPLICATE KEY UPDATE v = NOW()');
flock($lock, LOCK_UN);
