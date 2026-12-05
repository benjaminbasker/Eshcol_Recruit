<?php
declare(strict_types=1);

namespace Eshcol\Ats\Controllers;

use Eshcol\Ats\Auth;
use Eshcol\Ats\Http;
use Eshcol\Ats\Services\ClientAgreements;
use Eshcol\Ats\View;

/**
 * The client agreement (5 Dec 2026). Your side (owner only: it is money and legal): preview, send, upload a signed
 * copy, open any copy. The client's side: a personal link to read and accept it, no sign-in.
 */
final class AgreementController extends Controller
{
    private function svc(): ClientAgreements
    {
        return new ClientAgreements($this->app);
    }

    /** Preview, as the chosen contact would get it, and the send form. */
    public function show(int $id): never
    {
        Auth::requireOwner();
        $client = $this->findOr404('clients', $id);
        $contacts = $this->db->all('SELECT * FROM client_contacts WHERE client_id = ? ORDER BY id', [$id]);
        $cid = (int) ($_GET['contact'] ?? 0) ?: (int) ($contacts[0]['id'] ?? 0);
        $p = $this->svc()->preview($id, $cid ?: null);
        $this->view('clients/agreement', ['title' => 'Agreement · ' . $client['name'], 'client' => $client, 'contacts' => $contacts, 'contactId' => $cid,
            'p' => $p, 'history' => $this->svc()->forClient($id)]);
    }

    /** The PDF: the preview (no ?a), or a copy that was sent, accepted or uploaded. */
    public function pdf(int $id): never
    {
        Auth::requireOwner();
        $this->findOr404('clients', $id);
        $aid = (int) ($_GET['a'] ?? 0);
        if ($aid) {
            $a = $this->db->one('SELECT * FROM client_agreements WHERE id = ? AND client_id = ?', [$aid, $id]);
            if (!$a) {
                Http::abort(404);
            }
            if ($a['status'] === 'signed') {
                $this->sendFile($this->app->storage((string) $a['file_path']), (string) $a['file_name']);
            }
            $this->sendPdf($this->svc()->pdf($a), $this->svc()->fileName($a, $a['status'] === 'accepted' ? 'accepted' : 'sent'));
        }
        $p = $this->svc()->preview($id, (int) ($_GET['contact'] ?? 0) ?: null);
        $this->sendPdf($this->svc()->pdf(['client_id' => $id, 'status' => 'preview', 'accepted_at' => null, 'body_html' => $p['body'], 'accepted_name' => null]),
            ClientAgreements::TITLE . ' - preview.pdf');
    }

    public function send(int $id): never
    {
        $u = Auth::requireOwner();
        $this->findOr404('clients', $id);
        $r = $this->svc()->send($id, (int) ($_POST['contact_id'] ?? 0), (int) $u['id'], (string) $this->str('note', 1000));
        if (is_string($r)) {
            Http::flash('error', $r);
            Http::redirect('/clients/' . $id . '/agreement?contact=' . (int) ($_POST['contact_id'] ?? 0));
        }
        Http::flash('success', 'The agreement is on its way. You will get an email when it is accepted.');
        Http::redirect('/clients/' . $id . '#agreement');
    }

    public function upload(int $id): never
    {
        $u = Auth::requireOwner();
        $this->findOr404('clients', $id);
        $r = $this->svc()->uploadSigned($id, $_FILES['signed'] ?? [], (int) $u['id'], (string) ($_POST['signed_on'] ?? ''));
        Http::flash(is_string($r) ? 'error' : 'success', is_string($r) ? $r : 'The signed copy is saved. It is the agreement in force for this client.');
        Http::redirect('/clients/' . $id . '#agreement');
    }

    // ---------------------------------------------------------------- the client's side

    private function public(string $template, array $data, int $code = 200): never
    {
        http_response_code($code);
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex');
        echo View::render($template, $data + ['title' => ClientAgreements::TITLE], 'layout/public');
        exit;
    }

    private function byTokenOr410(string $token): array
    {
        $a = $this->svc()->byToken($token);
        if (!$a || $a['status'] === 'replaced') {
            $this->public('agreement/gone', ['replaced' => (bool) $a], 410);
        }
        return $a;
    }

    public function open(string|int $token): never
    {
        $a = $this->byTokenOr410((string) $token);
        $this->svc()->markOpened($a);
        $this->public('agreement/accept', ['a' => $a, 'token' => (string) $token, 'errors' => [], 'old' => ['name' => $a['signatory_name'], 'designation' => $a['signatory_designation']]]);
    }

    public function accept(string|int $token): never
    {
        $a = $this->byTokenOr410((string) $token);
        $old = ['name' => (string) ($_POST['name'] ?? ''), 'designation' => (string) ($_POST['designation'] ?? '')];
        $errors = $this->svc()->accept($a, $old['name'], $old['designation'], !empty($_POST['authorised']), Http::ip(), (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        if ($errors) {
            $this->public('agreement/accept', ['a' => $a, 'token' => (string) $token, 'errors' => $errors, 'old' => $old], 422);
        }
        Http::redirect('/agreement/' . rawurlencode((string) $token));
    }

    public function clientPdf(string|int $token): never
    {
        $a = $this->byTokenOr410((string) $token);
        $this->sendPdf($this->svc()->pdf($a), $this->svc()->fileName($a, $a['status'] === 'accepted' ? 'accepted' : 'sent'));
    }

    // ---------------------------------------------------------------- files

    private function sendPdf(string $pdf, string $name): never
    {
        header_remove('Content-Security-Policy');
        header('Content-Type: application/pdf');
        header('Cache-Control: private, no-store');
        header('Content-Disposition: inline; filename="' . preg_replace('/[^A-Za-z0-9 ()._-]/', '', $name) . '"');
        header('Content-Length: ' . strlen($pdf));
        echo $pdf;
        exit;
    }

    private function sendFile(string $path, string $name): never
    {
        if (!is_file($path)) {
            Http::abort(404);
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: 'application/octet-stream';
        header_remove('Content-Security-Policy');
        header('Content-Type: ' . $mime);
        header('Cache-Control: private, no-store');
        header('Content-Disposition: inline; filename="' . preg_replace('/[^A-Za-z0-9 ()._-]/', '', $name) . '"');
        header('Content-Length: ' . filesize($path));
        readfile($path);
        exit;
    }
}
