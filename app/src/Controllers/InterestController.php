<?php
declare(strict_types=1);

namespace Eshcol\Ats\Controllers;

use Eshcol\Ats\Audit;
use Eshcol\Ats\Auth;
use Eshcol\Ats\Http;
use Eshcol\Ats\Services\CandidateEmail;
use Eshcol\Ats\Services\Interest;

/**
 * "Ask them first" (30 Dec 2026): old CVs uploaded for one position and held. The list in three groups, the email as
 * it will read, his approval, and the answers. Owner only. See Services\Interest.
 */
final class InterestController extends Controller
{
    public function show(int $id): never
    {
        [$svc, $c] = $this->load($id);
        $this->view('interest/show', ['title' => 'Ask first: ' . $c['title'], 'c' => $c, 'people' => $svc->people($id), 'kinds' => Interest::kinds((string) $c['title']),
            'waiting' => $svc->waiting($id), 'bounces' => $svc->bounces($id)]);
    }

    /** The email exactly as it goes out (a made-up first name, links that go nowhere). */
    public function preview(int $id): never
    {
        [$svc, $c] = $this->load($id);
        $step = ($_GET['step'] ?? '') === 'reminder' ? 'reminder' : 'first';
        [$html] = CandidateEmail::render($svc->email($c, 'Priya', '#', $step, 'Indeed'));
        header_remove('X-Frame-Options');
        header('X-Frame-Options: SAMEORIGIN');
        header("Content-Security-Policy: default-src 'none'; img-src https: data:; style-src 'unsafe-inline'; frame-ancestors 'self'; form-action 'none'; base-uri 'none'");
        header('Content-Type: text/html; charset=utf-8');
        echo $html;
        exit;
    }

    /** Moves the ticked people to another group, before approval. */
    public function move(int $id): never
    {
        [$svc] = $this->load($id);
        $n = 0;
        foreach (array_map('intval', (array) ($_POST['person'] ?? [])) as $cid) {
            $n += $svc->move($id, $cid, (string) ($_POST['to'] ?? ''), (int) Auth::user()['id']) ? 1 : 0;
        }
        Http::flash($n ? 'ok' : 'error', $n ? "$n moved." : 'Tick at least one person first.');
        Http::redirect("/interest/$id");
    }

    /** What the email says about the job. Can still be changed after approval, for emails not yet sent. */
    public function email(int $id): never
    {
        $this->load($id);
        $url = trim((string) ($_POST['job_url'] ?? ''));
        if ($url !== '' && !preg_match('#^https://[^\s"\'<>]+$#', $url)) {
            Http::flash('error', 'The job link must start with https://');
            Http::redirect("/interest/$id#email");
        }
        $points = implode("\n", array_slice(array_values(array_filter(array_map(fn ($l) => mb_substr(trim($l, " \t-•"), 0, 200), explode("\n", str_replace("\r", '', (string) ($_POST['points'] ?? '')))))), 0, 10));
        $this->db->update('interest_campaigns', ['points' => $points, 'place' => $this->str('place', 160), 'job_url' => $url !== '' ? mb_substr($url, 0, 255) : null], $id);
        Http::flash('ok', 'Saved. The email on this page shows the new wording.');
        Http::redirect("/interest/$id#email");
    }

    public function approve(int $id): never
    {
        [$svc, $c] = $this->load($id);
        $r = $svc->approve($id, (int) Auth::user()['id']);
        Http::flash(is_int($r) ? 'ok' : 'error', is_int($r) ? "Approved. $r people will be asked: up to {$c['first_day']} on the first day, then up to {$c['daily_cap']} a day, between 9 am and 7 pm." : $r);
        Http::redirect("/interest/$id");
    }

    public function pause(int $id): never
    {
        [$svc] = $this->load($id);
        if (($_POST['action'] ?? '') === 'pace') {
            $n = $svc->setPace($id, (int) ($_POST['per_day'] ?? 0));
            Audit::log('interest_list_pace', 'interest', $id, ['per_day' => $n]);
            Http::flash('ok', "Up to $n people a day now, today included, between 9 am and 7 pm.");
            Http::redirect("/interest/$id");
        }
        $pause = ($_POST['action'] ?? '') === 'pause';
        $svc->setPaused($id, $pause);
        Audit::log($pause ? 'interest_list_paused' : 'interest_list_resumed', 'interest', $id);
        Http::flash('ok', $pause ? 'Paused. Nothing more goes until you carry on.' : 'Sending again.');
        Http::redirect("/interest/$id");
    }

    /** Takes one person off the hold, from their own page: they are then treated like anyone else on file. */
    public function release(int $id): never
    {
        Auth::requireOwner();
        $this->findOr404('candidates', $id);
        Interest::release($this->app, $id);
        Audit::log('hold_ended', 'candidate', $id);
        Http::flash('ok', 'No longer held. Recruit can now add them to a position that suits them, and ask them for their details.');
        Http::redirect("/candidates/$id");
    }

    /** @return array{0: Interest, 1: array} */
    private function load(int $id): array
    {
        Auth::requireOwner();
        $svc = new Interest($this->app);
        $c = $svc->campaign($id);
        $c || Http::abort(404);
        return [$svc, $c];
    }
}
