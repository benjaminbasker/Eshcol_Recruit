<?php
declare(strict_types=1);

namespace Eshcol\Ats\Controllers;

use Eshcol\Ats\Audit;
use Eshcol\Ats\Http;
use Eshcol\Ats\Services\JobFiles;
use Eshcol\Ats\View;

/** The page a candidate opens from the WhatsApp "Job description & profile" button (30 Nov 2026). Public, read only. */
final class JobFilesController extends Controller
{
    public function show(string|int $token): never
    {
        $J = new JobFiles($this->app);
        $role = $J->role((string) $token);
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');
        if (!$role) {
            http_response_code(404);
            echo View::render('jobfiles/show', ['title' => 'Eshcol Global', 'role' => null, 'files' => [], 'token' => ''], 'layout/public');
            exit;
        }
        echo View::render('jobfiles/show', ['title' => $role['title'] . ' · Eshcol Global', 'role' => $role, 'files' => $J->files($role), 'token' => (string) $token], 'layout/public');
        exit;
    }

    public function jd(string|int $token): never
    {
        $this->serve((string) $token, 'jd');
    }

    public function profile(string|int $token): never
    {
        $this->serve((string) $token, 'profile');
    }

    private function serve(string $token, string $which): never
    {
        $J = new JobFiles($this->app);
        $role = $J->role($token);
        $d = $role ? ($J->files($role)[$which] ?? null) : null;
        if (!$d || !is_file($p = $this->app->storage($d['storage_path']))) {
            Http::abort(404);
        }
        Audit::log('job_file_opened', 'role', (int) $role['id'], ['file' => $which]);
        header_remove('Content-Security-Policy');
        header('X-Robots-Tag: noindex, nofollow');
        header('Content-Type: ' . $d['mime']);
        $name = ($which === 'jd' ? 'Job description' : 'Company profile') . ' - ' . preg_replace('/[^A-Za-z0-9 ._()-]/', '', (string) $role['title']) . '.' . strtolower(pathinfo($d['original_name'], PATHINFO_EXTENSION) ?: 'pdf');
        header('Content-Disposition: ' . ($d['mime'] === 'application/pdf' ? 'inline' : 'attachment') . '; filename="' . $name . '"');
        header('Content-Length: ' . filesize($p));
        readfile($p);
        exit;
    }
}
