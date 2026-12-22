<?php
declare(strict_types=1);

namespace Eshcol\Ats\Controllers;

use Eshcol\Ats\Audit;
use Eshcol\Ats\Auth;
use Eshcol\Ats\Http;
use Eshcol\Ats\View;
use Eshcol\Ats\Services\Interviews;
use Eshcol\Ats\Services\Shortlists;

final class InterviewController extends Controller
{
    // ---- Your side ----

    /** Adds the times the client gave you, for a role's round. */
    public function addSlots(int $roleId): never
    {
        $this->db->col('SELECT id FROM roles WHERE id = ?', [$roleId]) || Http::abort(404);
        $n = (new Interviews($this->app))->addSlots($roleId, (int) ($_POST['round'] ?? 1), (string) ($_POST['kind'] ?? 'virtual'),
            array_merge((array) ($_POST['times'] ?? []), Interviews::pickedTimes($_POST)), (int) ($_POST['duration'] ?? 30), 'you');
        Http::flash($n ? 'ok' : 'error', $n ? "$n time slot" . ($n === 1 ? '' : 's') . ' added. Now invite candidates to choose.' : 'No times added: enter at least one date and time in the future.');
        Http::redirect("/roles/$roleId#interviews");
    }

    public function deleteSlot(int $id): never
    {
        $s = $this->db->one('SELECT * FROM interview_slots WHERE id = ?', [$id]);
        $s || Http::abort(404);
        if ($s['interview_id']) {
            Http::flash('error', 'That time is already booked. Cancel the interview first.');
        } else {
            $this->db->run('DELETE FROM interview_slots WHERE id = ?', [$id]);
            Http::flash('ok', 'Time removed.');
        }
        Http::redirect('/roles/' . (int) $s['role_id'] . '#interviews');
    }

    /** Emails the candidate a link to choose one of the open times. */
    public function invite(int $appId): never
    {
        $a = $this->db->one('SELECT candidate_id, role_id FROM applications WHERE id = ?', [$appId]);
        $a || Http::abort(404);
        [$ok, $msg] = (new Interviews($this->app))->invite($appId, max(1, (int) ($_POST['round'] ?? 1)), (int) Auth::user()['id']);
        Http::flash($ok ? 'ok' : 'error', $msg);
        Http::redirect($this->back("/candidates/{$a['candidate_id']}#interviews"));
    }

    /**
     * One click invites everyone ready for a round to choose a time (20 Nov 2026): round 1, those the client marked
     * "Shortlist"; later rounds, those through the previous one. Only the ones still ticked are invited.
     */
    public function inviteShortlisted(int $roleId): never
    {
        $svc = new Interviews($this->app);
        $round = max(1, min(9, (int) ($_POST['round'] ?? 1)));
        $ready = $svc->readyFor($roleId, $round);
        $ticked = isset($_POST['apps']) ? array_map('intval', (array) $_POST['apps']) : null;
        $sent = 0;
        $last = '';
        foreach ($ready as $r) {
            if ($ticked !== null && !in_array($r['application_id'], $ticked, true)) {
                continue;
            }
            [$ok, $last] = $svc->invite($r['application_id'], $round, (int) Auth::user()['id']);
            $sent += $ok ? 1 : 0;
        }
        Http::flash($sent ? 'ok' : 'info', $sent ? "Round $round invitations sent to $sent candidate" . ($sent === 1 ? '' : 's') . '. Each can now choose a time.'
            : ($last !== '' ? $last : "Nobody to invite for round $round."));
        Http::redirect($this->back("/roles/$roleId#interviews"));
    }

    /** One in-person time for everyone ticked on a position (22 Dec 2026, HINE: candidates report together). */
    public function bookBatch(int $roleId): never
    {
        $this->db->col('SELECT id FROM roles WHERE id = ?', [$roleId]) || Http::abort(404);
        $ticked = array_map('intval', (array) ($_POST['batch'] ?? []));
        if (!$ticked) {
            Http::flash('error', 'Tick at least one candidate.');
            Http::redirect($this->back("/roles/$roleId#interviews"));
        }
        [$n, $not] = (new Interviews($this->app))->bookBatch($roleId, max(1, (int) ($_POST['round'] ?? 1)), $ticked, (string) ($_POST['when'] ?? ''),
            (int) ($_POST['duration'] ?? 60), (int) Auth::user()['id']);
        if ($n) {
            Http::flash('ok', "Booked $n candidate" . ($n === 1 ? '' : 's') . ' for ' . date('D j M, g:i A', (int) strtotime(str_replace('T', ' ', (string) ($_POST['when'] ?? '')))) . '. Each gets their own call letter.');
        }
        if ($not) {
            Http::flash('error', 'Not booked: ' . implode('; ', array_slice($not, 0, 8)) . (count($not) > 8 ? '; and ' . (count($not) - 8) . ' more' : '') . '.');
        }
        Http::redirect($this->back("/roles/$roleId#interviews"));
    }

    /** Corrects an interview's round without emailing anyone (23 Nov 2026). */
    public function correctRound(int $id): never
    {
        $iv = $this->db->one('SELECT i.*, a.candidate_id FROM interviews i JOIN applications a ON a.id = i.application_id WHERE i.id = ?', [$id]);
        $iv || Http::abort(404);
        [$ok, $msg] = (new Interviews($this->app))->correctRound($id, (int) ($_POST['round'] ?? 0), (int) Auth::user()['id']);
        Http::flash($ok ? 'ok' : 'error', $msg);
        Http::redirect($this->back("/candidates/{$iv['candidate_id']}#interviews"));
    }

    /** Moves a booked interview to another time, same round; the candidate and client are emailed. */
    public function reschedule(int $id): never
    {
        $iv = $this->db->one('SELECT i.*, a.candidate_id FROM interviews i JOIN applications a ON a.id = i.application_id WHERE i.id = ?', [$id]);
        $iv || Http::abort(404);
        $round = isset($_POST['round']) && $_POST['round'] !== '' ? (int) $_POST['round'] : null;
        [$ok, $msg] = (new Interviews($this->app))->reschedule($id, (string) ($_POST['when'] ?? ''), (int) ($_POST['duration'] ?? 0), (string) ($_POST['kind'] ?? ''),
            ['meeting_link' => $_POST['meeting_link'] ?? '', 'address' => $_POST['address'] ?? '', 'maps_url' => $_POST['maps_url'] ?? ''], $round, (int) Auth::user()['id']);
        Http::flash($ok ? 'ok' : 'error', $msg);
        Http::redirect($this->back("/candidates/{$iv['candidate_id']}#interviews"));
    }

    /** Cancels a booking and sends the candidate a link to choose another of the client's times, same round. */
    public function chooseAgain(int $id): never
    {
        $iv = $this->db->one('SELECT i.*, a.candidate_id FROM interviews i JOIN applications a ON a.id = i.application_id WHERE i.id = ?', [$id]);
        $iv || Http::abort(404);
        [$ok, $msg] = (new Interviews($this->app))->chooseAgain($id, (int) Auth::user()['id']);
        Http::flash($ok ? 'ok' : 'error', $msg);
        Http::redirect($this->back("/candidates/{$iv['candidate_id']}#interviews"));
    }

    /** Books a time agreed on the phone, and sends the call letter. */
    public function book(int $appId): never
    {
        $a = $this->db->one('SELECT candidate_id FROM applications WHERE id = ?', [$appId]);
        $a || Http::abort(404);
        [$ok, $msg] = (new Interviews($this->app))->book($appId, max(1, (int) ($_POST['round'] ?? 1)), (string) ($_POST['kind'] ?? 'virtual'),
            (string) ($_POST['when'] ?? ''), (int) ($_POST['duration'] ?? 30),
            ['meeting_link' => $_POST['meeting_link'] ?? '', 'address' => $_POST['address'] ?? '', 'maps_url' => $_POST['maps_url'] ?? ''], (int) Auth::user()['id']);
        Http::flash($ok ? 'ok' : 'error', $msg);
        Http::redirect($this->back("/candidates/{$a['candidate_id']}#interviews"));
    }

    public function outcome(int $id): never
    {
        $iv = $this->db->one('SELECT i.*, a.candidate_id FROM interviews i JOIN applications a ON a.id = i.application_id WHERE i.id = ?', [$id]);
        $iv || Http::abort(404);
        $u = Auth::user();
        $note = (new Interviews($this->app))->outcome($id, (string) ($_POST['outcome'] ?? ''), trim((string) ($_POST['feedback'] ?? '')), (int) $u['id'], ($u['role'] ?? '') === 'owner');
        $note ? Http::flash('error', $note) : Http::flash('ok', 'Saved: ' . (Interviews::OUTCOMES[$_POST['outcome'] ?? ''] ?? 'outcome') . '.');
        Http::redirect($this->back("/candidates/{$iv['candidate_id']}#interviews"));
    }

    /** Your scores for an interview (plan 9.3). */
    public function scores(int $id): never
    {
        $iv = $this->db->one('SELECT i.*, a.candidate_id FROM interviews i JOIN applications a ON a.id = i.application_id WHERE i.id = ?', [$id]);
        $iv || Http::abort(404);
        $n = (new \Eshcol\Ats\Services\Scorecards($this->app))->score($id, 'eshcol', (int) Auth::user()['id'], (array) ($_POST['score'] ?? []));
        Http::flash('ok', $n ? 'Scores saved.' : 'No scores given.');
        Http::redirect($this->back("/candidates/{$iv['candidate_id']}#iv-$id"));
    }

    /** The things a position's interviews are scored on (plan 9.3). */
    public function scorecard(int $id): never
    {
        $this->db->col('SELECT 1 FROM roles WHERE id = ?', [$id]) || Http::abort(404);
        $err = (new \Eshcol\Ats\Services\Scorecards($this->app))->setCriteria($id, (array) ($_POST['label'] ?? []), (int) Auth::user()['id']);
        Http::flash($err ? 'error' : 'ok', $err ?? 'Scorecard saved.');
        Http::redirect($this->back("/roles/$id#scorecard"));
    }

    public function cancel(int $id): never
    {
        $iv = $this->db->one('SELECT i.*, a.candidate_id FROM interviews i JOIN applications a ON a.id = i.application_id WHERE i.id = ?', [$id]);
        $iv || Http::abort(404);
        $told = (new Interviews($this->app))->cancel($id, (int) Auth::user()['id'], !empty($_POST['tell_candidate']), !empty($_POST['tell_client']), mb_substr(trim((string) ($_POST['reason'] ?? '')), 0, 300));
        Http::flash('ok', 'Interview cancelled; the time is free again.' . ($told !== '' ? " $told" : ($iv['status'] === 'booked' ? ' Nobody was emailed.' : '')));
        Http::redirect($this->back("/candidates/{$iv['candidate_id']}#interviews"));
    }

    /** The call letter as it was (or will be) sent, for a quick look. */
    public function letter(int $id): never
    {
        $svc = new Interviews($this->app);
        $iv = $this->db->one('SELECT * FROM interviews WHERE id = ?', [$id]);
        ($iv && $iv['starts_at']) || Http::abort(404);
        [$subject, $body] = $svc->letter($iv, $svc->application((int) $iv['application_id']));
        Http::json(['subject' => $subject, 'body' => $body]);
    }

    private function back(string $default): string
    {
        $b = (string) ($_POST['back'] ?? '');
        return preg_match('#^/(?![/\\\\])[^\s]*$#', $b) ? $b : $default;
    }

    // ---- The candidate's side (public, reached only through their link) ----

    public function choose(string|int $token): never
    {
        $this->page((string) $token, null);
    }

    public function pick(string|int $token): never
    {
        $svc = new Interviews($this->app);
        $iv = $svc->byToken((string) $token);
        if (!$iv) {
            $this->page((string) $token, null);
        }
        if (isset($_POST['none'])) {
            $svc->noneWork($iv, mb_substr(trim((string) ($_POST['message'] ?? '')), 0, 1000));
            $this->publicPage('questionnaire/message', ['heading' => 'Thank you, we will be in touch', 'body' => 'We have told the recruiter that these times don\'t work for you. They will contact you shortly to find another time.']);
        }
        [$ok, $msg] = $svc->pick($iv, (int) ($_POST['slot'] ?? 0));
        $this->page((string) $token, $ok ? null : $msg);
    }

    public function ics(string|int $token): never
    {
        $svc = new Interviews($this->app);
        $iv = $svc->byToken((string) $token);
        if (!$iv || $iv['status'] !== 'booked') {
            Http::abort(404);
        }
        header_remove('Content-Security-Policy');
        header('Content-Type: text/calendar; charset=utf-8');
        header('Content-Disposition: attachment; filename="Interview.ics"');
        echo $svc->ics($iv, $svc->application((int) $iv['application_id']), false);
        exit;
    }

    /** The client's logo on the candidate's interview page. */
    public function logo(string|int $token): never
    {
        $svc = new Interviews($this->app);
        $iv = $svc->byToken((string) $token);
        $iv || Http::abort(404);
        $a = $svc->application((int) $iv['application_id']);
        (new \Eshcol\Ats\Services\ClientLogos($this->app))->send((int) $a['client_id']);
    }

    private function page(string $token, ?string $error): never
    {
        $svc = new Interviews($this->app);
        $iv = $svc->byToken($token);
        if (!$iv || $iv['status'] === 'cancelled') {
            $this->publicPage('questionnaire/message', ['heading' => 'This link isn\'t valid any more', 'body' => 'The interview may have been rearranged. Please check your latest email from us, or reply to it and we will help.'], 404);
        }
        $a = $svc->application((int) $iv['application_id']);
        $this->publicPage('interview/choose', ['iv' => $iv, 'a' => $a, 'slots' => $iv['status'] === 'choosing' ? $svc->openSlots((int) $a['role_id'], (int) $iv['round']) : [],
            'token' => $token, 'error' => $error, 'when' => $iv['starts_at'] ? $svc->when($iv) : null, 'title' => 'Your interview']);
    }

    private function publicPage(string $template, array $data, int $code = 200): never
    {
        http_response_code($code);
        echo View::render($template, $data + ['title' => 'Eshcol Global'], 'layout/public');
        exit;
    }

    // ---- The client suggests times from their shortlist page ----

    public function clientSlots(string|int $token): never
    {
        $s = (new Shortlists($this->app))->byToken((string) $token);
        if (!$s || !in_array($s['status'], ['sent', 'viewed', 'answered'], true) || strtotime($s['expires_at']) < time()) {
            Http::abort(404);
        }
        // A window and an interview length (13 Nov 2026): 5–6 pm at 20 minutes is three times. Single times still work.
        $len = (int) ($_POST['duration'] ?? 30);
        $len = in_array($len, \Eshcol\Ats\Services\ClientPortal::LENGTHS, true) ? $len : 30;
        // Several days at once (16 Nov 2026): date[], from[], to[] rows.
        $times = array_merge((array) ($_POST['times'] ?? []), \Eshcol\Ats\Services\ClientPortal::daysTimes($_POST, $len));
        $n = (new Interviews($this->app))->addSlots((int) $s['role_id'], max(1, (int) ($_POST['round'] ?? 1)), (string) ($_POST['kind'] ?? 'virtual'),
            $times, $len, 'client', (int) $s['id']);
        if ($n) {
            Audit::log('client_slots_added', 'shortlist', (int) $s['id'], ['count' => $n]);
            $this->notifySlots($s, $n, \Eshcol\Ats\Services\ClientPortal::timesSummary(\Eshcol\Ats\Services\ClientPortal::daysTimes($_POST, $len), $len));
        }
        http_response_code(200);
        echo View::render('questionnaire/message', ['title' => 'Eshcol Global', 'heading' => $n ? 'Thank you, we have your times' : 'No times were added',
            'body' => $n ? "We have $n time" . ($n === 1 ? '' : 's') . ' from you. We will offer them to the candidates you shortlisted and confirm each interview with you.' : 'Please go back and enter at least one date and time in the future.'], 'layout/public');
        exit;
    }

    private function notifySlots(array $s, int $n, string $when = ''): void
    {
        $url = rtrim((string) ($this->app->config['app']['url'] ?? ''), '/');
        $text = "{$s['client']} suggested $n interview time" . ($n === 1 ? '' : 's') . " for {$s['title']}" . ($when !== '' ? ": $when" : '') . ".\n\nOpen the role to invite the shortlisted candidates to choose: $url/roles/{$s['role_id']}#interviews\n";
        foreach ($this->db->all("SELECT DISTINCT email, name FROM users WHERE is_active = 1 AND (role = 'owner' OR id = ?)", [(int) $s['created_by']]) as $u) {
            (new \Eshcol\Ats\Services\Mailer($this->app))->enqueue(['kind' => 'client_reply', 'to_email' => $u['email'], 'to_name' => $u['name'],
                'subject' => "{$s['client']} suggested interview times for {$s['title']}", 'html' => '<p style="font-family:Arial, sans-serif; font-size:15px;">' . nl2br(htmlspecialchars($text)) . '</p>', 'text' => $text, 'priority' => 15]);
        }
    }
}
