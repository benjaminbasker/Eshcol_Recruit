<?php
declare(strict_types=1);

namespace Eshcol\Ats\Controllers;

use Eshcol\Ats\Auth;
use Eshcol\Ats\Http;
use Eshcol\Ats\Services\FieldInventory;

/** Settings › Skills inventory (5 Dec 2026): each field's skills and wordings, the official NQR files, and the exceptions. */
final class SkillsInventoryController extends Controller
{
    public function index(): never
    {
        Auth::requireOwner();
        $inv = new FieldInventory($this->app);
        $inUse = $inv->fieldsInUse();
        $runs = array_column($this->db->all('SELECT * FROM field_inventory_runs'), null, 'function_code');
        $names = array_column($this->db->all('SELECT code, name FROM functions'), 'name', 'code');
        $codes = array_values(array_unique(array_merge(array_keys($inUse), array_keys($runs))));
        $fields = [];
        foreach ($codes as $c) {
            $fields[$c] = [
                'name' => $names[$c] ?? $c, 'in_use' => isset($inUse[$c]), 'run' => $runs[$c] ?? null, 'cvs' => $inv->cvsInField($c),
                'skills' => $this->db->all('SELECT * FROM field_skills WHERE function_code = ? ORDER BY id', [$c]),
                'files' => $this->db->all('SELECT id, nqr_id, title, level, sector, status, error, fetched_at, page_url FROM nqr_files WHERE FIND_IN_SET(?, function_codes) ORDER BY title', [$c]),
            ];
        }
        $q = trim(mb_substr((string) ($_GET['q'] ?? ''), 0, 80));
        $this->view('settings/skills-inventory', ['title' => 'Skills inventory', 'fields' => $fields, 'due' => $inv->due(), 'twoFields' => $inv->inTwoFields(), 'names' => $names,
            'open' => (string) ($_GET['field'] ?? ''), 'catalogue' => $inv->catalogueSummary(), 'q' => $q, 'found' => $q !== '' ? $inv->searchCatalogue($q) : []]);
    }

    /** One official qualification file, as downloaded from the register. */
    public function nqrFile(int $id): never
    {
        Auth::requireOwner();
        $f = $this->findOr404('nqr_files', $id);
        $path = $f['file_path'] ? $this->app->storage((string) $f['file_path']) : '';
        if ($path === '' || !is_file($path)) {
            Http::abort(404);
        }
        header_remove('Content-Security-Policy');
        header('Content-Type: application/pdf');
        header('Cache-Control: private, max-age=86400');
        header('Content-Disposition: inline; filename="' . preg_replace('/[^A-Za-z0-9 ()._-]/', '', (string) $f['title']) . ' (NQR).pdf"');
        header('Content-Length: ' . filesize($path));
        readfile($path);
        exit;
    }

    /** An exception: a wording in two fields, taken out of one of them for good. */
    public function takeOut(): never
    {
        Auth::requireOwner();
        $code = strtoupper(substr((string) ($_POST['field'] ?? ''), 0, 3));
        $term = (string) ($_POST['term'] ?? '');
        $ok = (new FieldInventory($this->app))->takeOut($code, $term);
        Http::flash($ok ? 'success' : 'error', $ok ? "\"$term\" is out of that field's inventory. Positions already using it keep their words until they are written again." : 'That wording was not found.');
        Http::redirect('/settings/skills-inventory#two-fields');
    }
}
