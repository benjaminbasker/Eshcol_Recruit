<?php
declare(strict_types=1);

namespace Eshcol\Ats\Controllers;

use Eshcol\Ats\Auth;
use Eshcol\Ats\Http;
use Eshcol\Ats\Services\CandidateFacts;

/**
 * Facts for candidates on the position and client pages (12 Dec 2026): add a line, take one out, read the job
 * description again. What a candidate may be told when they ask on WhatsApp or by email.
 */
final class FactsController extends Controller
{
    public function addRole(int $id): never
    {
        if (!$this->db->col('SELECT 1 FROM roles WHERE id = ?', [$id])) {
            Http::abort(404);
        }
        $this->add('role', $id);
        Http::redirect("/roles/$id#facts");
    }

    public function addClient(int $id): never
    {
        if (!$this->db->col('SELECT 1 FROM clients WHERE id = ?', [$id])) {
            Http::abort(404);
        }
        $this->add('client', $id);
        Http::redirect("/clients/$id#facts");
    }

    /** "Read the job description again": fills the position's facts now (your own lines are kept). */
    public function fillRole(int $id): never
    {
        if (!$this->db->col('SELECT 1 FROM roles WHERE id = ?', [$id])) {
            Http::abort(404);
        }
        try {
            $n = (new CandidateFacts($this->app))->fill($id, true);
            Http::flash('ok', $n ? "$n fact(s) filled from the job description. Your own lines are kept." : 'Nothing more for candidates found in the job description.');
        } catch (\RuntimeException $e) {
            Http::flash('error', 'The job description could not be read: ' . preg_replace('/^(busy|stop):\s*/', '', $e->getMessage()));
        }
        Http::redirect("/roles/$id#facts");
    }

    public function remove(int $id): never
    {
        $f = (new CandidateFacts($this->app))->remove($id, (int) (Auth::user()['id'] ?? 0));
        if (!$f) {
            Http::abort(404);
        }
        Http::flash('ok', 'Fact taken out.');
        Http::redirect(($f['scope'] === 'role' ? '/roles/' : '/clients/') . (int) $f['scope_id'] . '#facts');
    }

    /** A question candidates asked, answered with a fact (or not one to answer): off the list. */
    public function gapDone(int $id): never
    {
        $g = $this->db->one('SELECT * FROM answer_gaps WHERE id = ?', [$id]);
        if (!$g) {
            Http::abort(404);
        }
        $this->db->run('UPDATE answer_gaps SET resolved_at = NOW() WHERE id = ?', [$id]);
        Http::redirect($g['role_id'] ? '/roles/' . (int) $g['role_id'] . '#facts' : '/reports');
    }

    private function add(string $scope, int $id): void
    {
        $key = (string) ($_POST['fact_key'] ?? 'other');
        $body = trim((string) ($_POST['body'] ?? ''));
        if ($body === '') {
            Http::flash('error', 'Write the fact first.');
            return;
        }
        (new CandidateFacts($this->app))->add($scope, $id, $key, $body, (int) (Auth::user()['id'] ?? 0));
        Http::flash('ok', 'Fact added. Candidates who ask get it from now on.');
    }
}
