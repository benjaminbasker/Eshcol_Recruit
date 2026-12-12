<?php
declare(strict_types=1);

namespace Eshcol\Ats\Controllers;

use Eshcol\Ats\Audit;
use Eshcol\Ats\Auth;
use Eshcol\Ats\Http;
use Eshcol\Ats\Services\AutoAnswers;
use Eshcol\Ats\Services\CandidateFaq;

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
            'rated' => $this->db->one('SELECT SUM(rating = 1) AS up, SUM(rating = -1) AS down FROM auto_answers WHERE rating IS NOT NULL') ?: []]);
    }

    public function settings(): never
    {
        Auth::requireOwner();
        $max = max(0, min(1000, (int) ($_POST['daily_max'] ?? AutoAnswers::DAILY_MAX)));
        foreach ([AutoAnswers::SETTING => empty($_POST['on']) ? '0' : '1', 'auto_answers_daily_max' => (string) $max] as $k => $v) {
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
        Http::redirect('/settings/whatsapp-answers#faq-' . ($saved ?: 'new'));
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
}
