<?php
declare(strict_types=1);

namespace Eshcol\Ats\Controllers;

use Eshcol\Ats\Audit;
use Eshcol\Ats\Auth;
use Eshcol\Ats\Http;
use Eshcol\Ats\Secrets;
use Eshcol\Ats\Services\RoadDistances;

/** Settings › Road distances (10 Dec 2026): the Google Routes key, a test, and how many lookups have been used. */
final class RoadController extends Controller
{
    public function index(): never
    {
        Auth::requireOwner();
        $R = new RoadDistances($this->app);
        $this->view('settings/road', ['title' => 'Road distances', 'road' => [
            'hasKey' => Secrets::has($this->app, RoadDistances::KEY),
            'on' => $this->app->setting('road_enabled', '1') === '1',
            'cap' => RoadDistances::dailyCap($this->app),
            'today' => $R->usedToday(),
            'month' => $R->usedThisMonth(),
            'counts' => $R->counts(),
            'lastError' => $this->db->col("SELECT error FROM road_routes WHERE status = 'failed' ORDER BY asked_at DESC LIMIT 1"),
        ]]);
    }

    public function save(): never
    {
        Auth::requireOwner();
        if (isset($_POST['forget'])) {
            Secrets::forget($this->app, RoadDistances::KEY);
            Audit::log('road_key_removed');
            Http::flash('info', 'Google key removed. Distances already found stay; new ones show in a straight line.');
            Http::redirect('/settings/road');
        }
        $key = trim((string) ($_POST['api_key'] ?? ''));
        if ($key !== '' && !preg_match('/^AIza[0-9A-Za-z_\-]{30,}$/', $key)) {
            Http::flash('error', 'That doesn\'t look like a Google API key (it starts with AIza). Nothing was saved.');
            Http::redirect('/settings/road');
        }
        if ($key !== '') {
            Secrets::put($this->app, RoadDistances::KEY, $key);
        }
        $cap = max(0, min(1000, (int) ($_POST['cap'] ?? RoadDistances::DAILY_CAP)));
        foreach (['road_enabled' => isset($_POST['enabled']) ? '1' : '0', 'road_daily_cap' => (string) $cap] as $k => $v) {
            $this->db->run('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [$k, $v]);
        }
        Audit::log('road_settings_saved', null, null, ['cap' => $cap, 'key_changed' => $key !== '', 'on' => isset($_POST['enabled'])]);
        Http::flash('ok', 'Saved.' . ($key !== '' ? ' The key is stored encrypted. Press "Test the key" to check it.' : ''));
        Http::redirect('/settings/road');
    }

    public function test(): never
    {
        Auth::requireOwner();
        [$ok, $msg] = (new RoadDistances($this->app))->test();
        Http::flash($ok ? 'ok' : 'error', $msg);
        Http::redirect('/settings/road');
    }
}
