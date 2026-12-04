<?php
declare(strict_types=1);

namespace Eshcol\Ats\Controllers;

use Eshcol\Ats\Audit;
use Eshcol\Ats\Auth;
use Eshcol\Ats\Http;
use Eshcol\Ats\Services\ScreeningChecklist;

/** The screening checklist (4 Dec 2026): your thumbs up / down on it, and the screening model setting. */
final class ChecklistController extends Controller
{
    public function rate(int $id): never
    {
        $a = $this->findOr404('applications', $id);
        if (!\Eshcol\Ats\Access::allows(Auth::user(), 'application', $id)) {
            Http::abort(403);
        }
        $verdict = (string) ($_POST['verdict'] ?? '');
        if (!in_array($verdict, ['up', 'down'], true)) {
            Http::abort(400);
        }
        (new ScreeningChecklist($this->app))->feedback($id, (int) Auth::user()['id'], $verdict, $this->str('note', 300) ?? '');
        Audit::log('screening_feedback', 'candidate', (int) $a['candidate_id'], ['role' => (int) $a['role_id'], 'verdict' => $verdict]);
        if (($_POST['ajax'] ?? '') === '1') {
            Http::json(['ok' => true, 'verdict' => $verdict]);
        }
        Http::flash('ok', $verdict === 'up' ? 'Thanks: marked as right.' : 'Thanks: marked as wrong. It shows on Reports.');
        Http::redirect('/candidates/' . (int) $a['candidate_id'] . '#app-' . $id);
    }

    /** "checklist" (one point missed stays in) or "rules" (the old way), and the distance that counts as near. Owner only. */
    public function settings(): never
    {
        Auth::requireOwner();
        $model = ($_POST['model'] ?? '') === 'rules' ? 'rules' : 'checklist';
        $km = max(0, min(1000, (int) ($_POST['near_km'] ?? 100)));
        foreach (['screening_model' => $model, 'screening_near_km' => (string) $km] as $k => $v) {
            $this->db->run('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [$k, $v]);
        }
        Audit::log('screening_model_saved', null, null, ['model' => $model, 'near_km' => $km]);
        Http::flash('ok', $model === 'rules' ? 'Back to the old rules: any one rule missed is Not suitable.' : "Checklist screening on: one point missed stays in, unless they live more than $km km away.");
        $back = (string) ($_POST['back'] ?? '');
        Http::redirect(preg_match('#^/(?![/\\\\])[^\s]*$#', $back) ? $back : '/settings');
    }
}
