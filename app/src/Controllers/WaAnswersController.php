<?php
declare(strict_types=1);

namespace Eshcol\Ats\Controllers;

use Eshcol\Ats\Audit;
use Eshcol\Ats\Auth;
use Eshcol\Ats\Http;
use Eshcol\Ats\Services\AnswerTrial;
use Eshcol\Ats\Services\AutoAnswers;
use Eshcol\Ats\Services\CandidateFaq;
use Eshcol\Ats\Services\StrangerAnswers;

/**
 * Settings › WhatsApp answers (12 Dec 2026): Claude's answers on or off, the daily ceiling, and the Candidate FAQ, each
 * entry editable. Also the thumbs on Reports › Answered by Claude.
 */
final class WaAnswersController extends Controller
{
    public function index(): never
    {
        Auth::requireOwner();
        $this->view('settings/wa-answers', ['title' => 'WhatsApp answers',
            'on' => $this->app->setting(AutoAnswers::SETTING, '1') === '1',
            'max' => (int) $this->app->setting('auto_answers_daily_max', (string) AutoAnswers::DAILY_MAX),
            'entries' => (new CandidateFaq($this->app))->entries('candidate', false),
            'services' => (new CandidateFaq($this->app))->entries('services', false),
            'strangers' => $this->app->setting(StrangerAnswers::SETTING, '1') === '1',
            'rated' => $this->db->one('SELECT SUM(rating = 1) AS up, SUM(rating = -1) AS down FROM auto_answers WHERE rating IS NOT NULL') ?: []]);
    }

    public function settings(): never
    {
        Auth::requireOwner();
        $max = max(0, min(1000, (int) ($_POST['daily_max'] ?? AutoAnswers::DAILY_MAX)));
        foreach ([AutoAnswers::SETTING => empty($_POST['on']) ? '0' : '1', StrangerAnswers::SETTING => empty($_POST['strangers']) ? '0' : '1', 'auto_answers_daily_max' => (string) $max] as $k => $v) {
            $this->db->run('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [$k, $v]);
        }
        Audit::log('wa_answers_settings', 'setting', null, ['on' => !empty($_POST['on']), 'max' => $max]);
        Http::flash('ok', 'Saved.');
        Http::redirect('/settings/whatsapp-answers');
    }

    /** One FAQ entry: id 0 adds a new one. */
    public function save(int $id): never
    {
        $u = Auth::requireOwner();
        if ($id && !$this->db->col('SELECT 1 FROM kb_entries WHERE id = ?', [$id])) {
            Http::abort(404);
        }
        $saved = (new CandidateFaq($this->app))->save($id ?: null, $_POST, (int) $u['id']);
        Http::flash($saved ? 'ok' : 'error', $saved ? 'Saved. Recruit uses it from the next message.' : 'A title and an answer are needed.');
        Http::redirect('/settings/whatsapp-answers#faq-' . ($saved ?: 'new-' . (($_POST['section'] ?? '') === 'services' ? 'services' : 'candidate')));
    }

    /** 👍 / 👎 on one of Claude's answers (Reports). Pressing the same thumb again takes it off. */
    public function rate(int $id): never
    {
        Auth::requireOwner();
        $row = $this->db->one('SELECT id, rating FROM auto_answers WHERE id = ?', [$id]);
        if (!$row) {
            Http::abort(404);
        }
        $v = ($_POST['v'] ?? '') === 'down' ? -1 : 1;
        $new = (int) $row['rating'] === $v ? null : $v;
        $this->db->run('UPDATE auto_answers SET rating = ?, rated_at = ? WHERE id = ?', [$new, $new === null ? null : date('Y-m-d H:i:s'), $id]);
        Audit::log('auto_answer_rated', null, null, ['id' => $id, 'rating' => $new]);
        Http::redirect('/reports#aa-' . $id);
    }

    /** 👍 / 👎 on an answer to a number not in Recruit (Stage 3). */
    public function rateStranger(int $id): never
    {
        Auth::requireOwner();
        $row = $this->db->one('SELECT id, rating FROM stranger_answers WHERE id = ?', [$id]);
        if (!$row) {
            Http::abort(404);
        }
        $v = ($_POST['v'] ?? '') === 'down' ? -1 : 1;
        $new = (int) $row['rating'] === $v ? null : $v;
        $this->db->run('UPDATE stranger_answers SET rating = ?, rated_at = ? WHERE id = ?', [$new, $new === null ? null : date('Y-m-d H:i:s'), $id]);
        Audit::log('stranger_answer_rated', null, null, ['id' => $id, 'rating' => $new]);
        Http::redirect('/reports#sa-' . $id);
    }

    /** A company enquiry he has followed up: off My day. */
    public function followed(int $id): never
    {
        Auth::requireOwner();
        $this->db->run('UPDATE stranger_answers SET followed_up_at = COALESCE(followed_up_at, NOW()) WHERE id = ?', [$id]);
        Http::flash('ok', 'Marked as followed up.');
        Http::redirect((string) ($_POST['back'] ?? '') === 'day' ? '/' : '/reports#sa-' . $id);
    }

    /** The trial (Stage 4): the last 30 days read again, nothing sent; he marks each result. */
    public function trial(): never
    {
        Auth::requireOwner();
        $t = new AnswerTrial($this->app);
        $run = $t->latest();
        $show = in_array($_GET['show'] ?? '', ['answered', 'left', 'unmarked', 'all'], true) ? $_GET['show'] : 'answered';
        $this->view('settings/wa-trial', ['title' => 'WhatsApp answers trial', 'run' => $run, 'show' => $show,
            'summary' => $run ? $t->summary((int) $run['id']) : null, 'items' => $run ? $t->items((int) $run['id'], $show) : []]);
    }

    public function trialStart(): never
    {
        $u = Auth::requireOwner();
        $t = new AnswerTrial($this->app);
        $run = $t->latest();
        if ($run && $run['finished_at'] === null) {
            Http::flash('error', 'A trial is still running.');
            Http::redirect('/settings/whatsapp-answers/trial');
        }
        $id = $t->start((int) $u['id']);
        $n = (int) $this->db->col('SELECT total FROM answer_trial_runs WHERE id = ?', [$id]);
        Http::flash('ok', $n ? "Trial started: $n messages from the last 30 days. Claude reads " . AnswerTrial::BATCH . ' every few minutes; nothing is sent. Come back in about ' . max(5, (int) ceil($n / AnswerTrial::BATCH) * 3) . ' minutes.' : 'No messages in the last 30 days to try.');
        Http::redirect('/settings/whatsapp-answers/trial');
    }

    public function trialMark(int $id): never
    {
        Auth::requireOwner();
        $ok = (new AnswerTrial($this->app))->mark($id, (string) ($_POST['mark'] ?? ''), isset($_POST['note']) ? (string) $_POST['note'] : null);
        if (!$ok) {
            Http::abort(404);
        }
        $show = in_array($_POST['show'] ?? '', ['answered', 'left', 'unmarked', 'all'], true) ? $_POST['show'] : 'answered';
        Http::redirect('/settings/whatsapp-answers/trial?show=' . $show . '#t-' . $id);
    }
}
