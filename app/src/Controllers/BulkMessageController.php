<?php
declare(strict_types=1);

namespace Eshcol\Ats\Controllers;

use Eshcol\Ats\Auth;
use Eshcol\Ats\Http;
use Eshcol\Ats\Services\BulkMessage;

/**
 * "Email everyone on this position" (30 Nov 2026). Owner only. Write, Preview (who it goes to and how it reads), then
 * Send: the send button carries the count you saw, and nothing goes if the list has changed since.
 */
final class BulkMessageController extends Controller
{
    private function role(int $id): array
    {
        Auth::requireOwner();
        $r = $this->db->one('SELECT r.*, c.name AS client FROM roles r JOIN clients c ON c.id = r.client_id WHERE r.id = ?', [$id]);
        if (!$r || (int) $r['is_pool'] === 1) {
            Http::abort(404);
        }
        return $r;
    }

    private function form(array $role, array $in, ?array $preview = null): never
    {
        $B = new BulkMessage($this->app);
        $stages = $B->stages((int) $role['id']);
        $this->view('roles/email-all', ['title' => 'Email everyone · ' . $role['title'], 'role' => $role, 'stages' => $stages,
            'elsewhere' => count($B->elsewhere($role)), 'docs' => $B->docs($role), 'in' => $in + [
                'subject' => '', 'body' => "Dear {first},\n\n",
                'stages' => array_keys(array_filter($stages, fn ($s) => $s['kind'] === 'active')),
                'elsewhere' => false, 'docs' => array_column($B->docs($role), 'id'),
            ], 'preview' => $preview]);
    }

    private function input(): array
    {
        return ['subject' => trim((string) ($_POST['subject'] ?? '')), 'body' => trim(str_replace("\r\n", "\n", (string) ($_POST['body'] ?? ''))),
            'stages' => array_map('intval', (array) ($_POST['stage'] ?? [])), 'elsewhere' => !empty($_POST['elsewhere']),
            'docs' => array_map('intval', (array) ($_POST['doc'] ?? []))];
    }

    public function show(int $id): never
    {
        $this->form($this->role($id), []);
    }

    public function preview(int $id): never
    {
        $role = $this->role($id);
        $in = $this->input();
        $B = new BulkMessage($this->app);
        $people = $B->recipients($role, $in['stages'], $in['elsewhere']);
        $error = $in['subject'] === '' ? 'Write a subject.' : ($in['body'] === '' ? 'Write the message.' : (!$people ? 'Nobody to send to: tick at least one group with people in it.' : null));
        $this->form($role, $in, ['error' => $error, 'people' => $people, 'sample' => $people ? BulkMessage::personalise($in['body'], $people[0]) : '']);
    }

    public function send(int $id): never
    {
        $role = $this->role($id);
        $in = $this->input();
        $B = new BulkMessage($this->app);
        $count = count($B->recipients($role, $in['stages'], $in['elsewhere']));
        if ($in['subject'] === '' || $in['body'] === '' || $count === 0 || $count !== (int) ($_POST['confirm'] ?? -1)) {
            Http::flash('error', 'Not sent: the list changed since your preview, or something is missing. Preview again.');
            $this->form($role, $in);
        }
        $r = $B->send($role, (int) Auth::user()['id'], $in['subject'], $in['body'], $in['stages'], $in['elsewhere'], $in['docs']);
        Http::flash('ok', "Queued for {$r['sent']} people" . ($r['files'] ? " with {$r['files']} file" . ($r['files'] === 1 ? '' : 's') : '') . ($r['skipped'] ? "; {$r['skipped']} could not be sent" : '')
            . '. They go out over the next few minutes; replies come into each person\'s Messages.');
        Http::redirect('/roles/' . (int) $role['id']);
    }
}
