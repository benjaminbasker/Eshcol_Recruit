<?php
declare(strict_types=1);

namespace Eshcol\Ats\Controllers;

use Eshcol\Ats\Auth;
use Eshcol\Ats\Http;
use Eshcol\Ats\Services\Mailer;
use Eshcol\Ats\Services\Outreach;

/**
 * "Emails to colleges and others" (6 Dec 2026). Owner only. Write once, one email per recipient with their own
 * greeting, from your own address, now or at a time you choose. Each can be viewed, and cancelled until it goes.
 */
final class OutreachController extends Controller
{
    private function page(array $in = [], array $problems = []): never
    {
        $O = new Outreach($this->app);
        [$from, $fromName] = (new Mailer($this->app))->senderFor(Outreach::KIND);
        $this->view('outreach/index', ['title' => 'Emails to colleges and others', 'rows' => $O->list(),
            'from' => $from, 'fromName' => $fromName, 'own' => trim((string) $this->app->setting('client_from_email', '')) !== '',
            'problems' => $problems, 'in' => $in + ['recipients' => '', 'subject' => '', 'body' => '', 'date' => '', 'time' => '']]);
    }

    public function index(): never
    {
        Auth::requireOwner();
        $this->page();
    }

    public function queue(): never
    {
        Auth::requireOwner();
        $in = ['recipients' => (string) ($_POST['recipients'] ?? ''), 'subject' => trim((string) ($_POST['subject'] ?? '')),
            'body' => trim(str_replace("\r\n", "\n", (string) ($_POST['body'] ?? ''))), 'date' => (string) ($_POST['date'] ?? ''), 'time' => (string) ($_POST['time'] ?? '')];
        [$people, $problems] = Outreach::parseRecipients($in['recipients']);
        [$when, $whenProblem] = Outreach::parseWhen($in['date'], $in['time']);
        if ($whenProblem) {
            $problems[] = $whenProblem;
        }
        if (!$people && !$problems) {
            $problems[] = 'Add at least one email address.';
        }
        if ($in['subject'] === '' || mb_strlen($in['subject']) > 200) {
            $problems[] = 'Write a subject (up to 200 letters).';
        }
        if ($in['body'] === '' || mb_strlen($in['body']) > 12000) {
            $problems[] = 'Write the message.';
        }
        $uploads = [];
        foreach ((array) ($_FILES['files']['name'] ?? []) as $i => $name) {
            if ((string) $name === '' && (int) ($_FILES['files']['error'][$i] ?? 4) === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $uploads[] = ['name' => $name, 'tmp_name' => $_FILES['files']['tmp_name'][$i] ?? '', 'error' => $_FILES['files']['error'][$i] ?? -1, 'size' => $_FILES['files']['size'][$i] ?? 0];
        }
        if (count($uploads) > Outreach::MAX_FILES) {
            $problems[] = 'Attach at most ' . Outreach::MAX_FILES . ' files.';
        }
        if ($problems) {
            $this->page($in, $problems); // files are chosen again
        }
        $O = new Outreach($this->app);
        $files = [];
        foreach ($uploads as $u) {
            [$f, $err] = $O->storeFile($u);
            if ($err) {
                $this->page($in, [$err]);
            }
            $files[] = $f;
        }
        $n = $O->queue($people, $in['subject'], $in['body'], $files, $when, (int) Auth::user()['id']);
        Http::flash('ok', "Queued $n email" . ($n === 1 ? '' : 's') . ($when ? ' to go on ' . date('j M \a\t g:i a', strtotime($when)) : ' to go in the next few minutes')
            . ($files ? ', each with ' . count($files) . ' file' . (count($files) === 1 ? '' : 's') : '') . '. You can view or cancel each one below until it goes.');
        Http::redirect('/outreach');
    }

    public function show(int $id): never
    {
        Auth::requireOwner();
        $row = $this->db->one('SELECT * FROM email_queue WHERE id = ? AND kind = ?', [$id, Outreach::KIND]);
        if (!$row) {
            Http::abort(404);
        }
        [$from, $fromName] = (new Mailer($this->app))->senderFor(Outreach::KIND);
        $meta = json_decode((string) ($row['meta'] ?? ''), true) ?: [];
        $this->view('outreach/show', ['title' => 'Email to ' . $row['to_email'], 'row' => $row, 'meta' => $meta,
            'from' => $from, 'fromName' => $fromName, 'cc' => Mailer::ccList($row),
            'bcc' => Mailer::selfCopy($from, $row, Mailer::ccList($row), (string) $this->app->setting('mail_from_email', 'resume@eshcolglobal.com'))]);
    }

    public function cancel(): never
    {
        Auth::requireOwner();
        $n = (new Outreach($this->app))->cancel((array) ($_POST['id'] ?? []));
        Http::flash($n ? 'ok' : 'error', $n ? "Cancelled $n email" . ($n === 1 ? '' : 's') . '.' : 'Nothing cancelled: those have already gone.');
        Http::redirect('/outreach');
    }
}
