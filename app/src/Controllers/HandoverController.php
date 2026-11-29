<?php
declare(strict_types=1);

namespace Eshcol\Ats\Controllers;

use Eshcol\Ats\Audit;
use Eshcol\Ats\Auth;
use Eshcol\Ats\Http;
use Eshcol\Ats\Services\ClientPortal;
use Eshcol\Ats\Services\Handover;
use Eshcol\Ats\Services\HrmsLink;
use Eshcol\Ats\View;

/**
 * Shared sign-in with the HRMS (29 Nov 2026, framework 6.5).
 *  - /go/hrms: a signed-in Recruit user goes to the HRMS without signing in again (contractors don't).
 *  - /handover?t=…: the pass from the HRMS. Signs in only someone who already has an active Recruit account with
 *    two-step sign-in, with their Recruit role: the HRMS grants nothing here.
 *  - /portal/attendance: a client's portal contact goes to the HRMS to confirm attendance. Whether they may is
 *    decided in the HRMS (HR lists who confirms, per client).
 */
final class HandoverController extends Controller
{
    public function goHrms(): never
    {
        $u = Auth::require();
        if (($u['role'] ?? '') === 'contractor') {
            Http::abort(403);
        }
        $pass = (new Handover($this->app))->make('hrms', 'staff', (string) $u['email'], (string) $u['name']);
        if (!$pass) {
            Http::flash('error', 'The link to the HRMS isn\'t set up yet (Settings › HRMS).');
            Http::redirect('/');
        }
        Audit::log('handover_out', 'user', (int) $u['id'], ['to' => 'hrms']);
        Http::redirect((new HrmsLink($this->app))->hrmsUrl() . '/handover?t=' . rawurlencode($pass));
    }

    public function in(): never
    {
        header('Referrer-Policy: no-referrer');
        $p = (new Handover($this->app))->accept((string) ($_GET['t'] ?? ''), 'recruit');
        if (is_string($p) || $p['kind'] !== 'staff') {
            Audit::log('handover_refused', null, null, ['why' => is_string($p) ? $p : 'not staff']);
            $this->message('Couldn\'t sign you in', is_string($p) ? $p : 'That sign-in link isn\'t valid.', 400);
        }
        $u = $this->db->one('SELECT id, totp_enabled FROM users WHERE email = ? AND is_active = 1', [$p['email']]);
        if (!$u || !(int) $u['totp_enabled']) {
            Audit::log('handover_refused', null, null, ['why' => 'no Recruit user', 'email' => $p['email']]);
            $this->message('No Recruit account for you', 'You are signed in to the HRMS, but Recruit has no account for ' . $p['email'] . ' with two-step sign-in set up. The owner can add you under Settings › Users.', 403);
        }
        Auth::complete((int) $u['id']);
        Audit::log('handover_in', 'user', (int) $u['id'], ['from' => 'hrms']);
        Http::redirect('/');
    }

    /** A client's contact, signed in to the portal, goes to the HRMS attendance pages. */
    public function portalAttendance(): never
    {
        $P = new ClientPortal($this->app);
        $me = $P->contactBySession((string) ($_COOKIE[Http::cookieName($this->app, 'eshcol_cp_')] ?? ''));
        if (!$me) {
            Http::redirect('/portal');
        }
        if (!empty($me['preview_by'])) {
            $this->portalMessage($me, 'Not in a preview', 'Attendance opens only for the client\'s own sign-in, not in your preview of the portal.');
        }
        $pass = (new Handover($this->app))->make('hrms', 'client', (string) $me['email'], (string) $me['name'], (int) $me['client_id']);
        if (!$pass) {
            $this->portalMessage($me, 'Attendance isn\'t open yet', 'Attendance isn\'t available yet. Please ask your Eshcol contact.');
        }
        Audit::log('portal_to_attendance', 'client', (int) $me['client_id'], ['contact' => (int) $me['id']]);
        Http::redirect((new HrmsLink($this->app))->hrmsUrl() . '/handover?t=' . rawurlencode($pass));
    }

    private function message(string $heading, string $body, int $code): never
    {
        http_response_code($code);
        header('Cache-Control: no-store');
        echo View::render('portal/message', ['title' => $heading, 'me' => null, 'heading' => $heading, 'body' => $body], 'layout/portal');
        exit;
    }

    private function portalMessage(array $me, string $heading, string $body): never
    {
        header('Cache-Control: no-store');
        echo View::render('portal/message', ['title' => 'Client portal', 'me' => $me, 'heading' => $heading, 'body' => $body], 'layout/portal');
        exit;
    }
}
