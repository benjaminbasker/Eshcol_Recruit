<?php
declare(strict_types=1);

namespace Eshcol\Ats\Controllers;

use Eshcol\Ats\Auth;
use Eshcol\Ats\Http;
use Eshcol\Ats\Services\SheetReader;
use Eshcol\Ats\Services\WaBridge;
use Eshcol\Ats\Services\WaLists;

/** WhatsApp to an Excel list (1 Jan 2027). Owner only: add the list, look at it, send a batch, read the answers. */
final class WaListController extends Controller
{
    private const MAX_BYTES = 5 * 1048576;

    public function index(): never
    {
        Auth::requireOwner();
        $this->page();
    }

    private function page(array $in = [], ?string $error = null): never
    {
        $L = new WaLists($this->app);
        $this->view('whatsapp/lists', ['title' => 'Message an Excel list', 'lists' => $L->all(), 'templates' => $L->templates(), 'error' => $error, 'in' => $in + ['name' => '', 'role_id' => 0, 'template' => '', 'source' => '', 'reply' => ''],
            'roles' => $this->db->all("SELECT r.id, r.title, r.code FROM roles r WHERE r.status = 'open' AND r.is_pool = 0 ORDER BY r.id DESC")]);
    }

    public function store(): never
    {
        Auth::requireOwner();
        if (isset($_POST['sync'])) {
            [$n, $err] = (new WaBridge($this->app))->syncTemplates();
            Http::flash($err ? 'error' : 'ok', $err ?? "Checked with Meta: $n templates read.");
            $back = (int) ($_POST['list'] ?? 0);
            Http::redirect('/whatsapp/lists' . ($back > 0 ? "/$back" : ''));
        }
        $in = ['name' => trim((string) ($_POST['name'] ?? '')), 'role_id' => (int) ($_POST['role_id'] ?? 0), 'template' => (string) ($_POST['template'] ?? ''),
            'source' => trim((string) ($_POST['source'] ?? '')), 'reply' => trim(str_replace("\r\n", "\n", (string) ($_POST['reply'] ?? '')))];
        $L = new WaLists($this->app);
        $f = $_FILES['sheet'] ?? [];
        $error = match (true) {
            $in['name'] === '' => 'Give the list a name.',
            !isset($L->templates()[$in['template']]) => 'Choose the WhatsApp template.',
            $in['source'] === '' => 'Say where the numbers came from.',
            mb_strlen($in['reply']) > WaLists::REPLY_MAX => 'The reply to "Interested" is too long (up to ' . WaLists::REPLY_MAX . ' characters).',
            $in['role_id'] > 0 && !$this->db->col("SELECT 1 FROM roles WHERE id = ? AND status = 'open' AND is_pool = 0", [$in['role_id']]) => 'That position is not open.',
            ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($f['tmp_name'] ?? '')) => 'Choose the Excel file.',
            (int) $f['size'] > self::MAX_BYTES => 'The file is larger than 5 MB.',
            default => null,
        };
        if ($error !== null) {
            $this->page($in, $error);
        }
        // Read where PHP put it; the file itself is not kept.
        [$rows, $error] = SheetReader::rows((string) $f['tmp_name'], (string) $f['name']);
        [$people, $error2] = $error === null ? SheetReader::people($rows) : [[], null];
        if ($error ??= $error2) {
            $this->page($in, $error);
        }
        $id = $L->create($in['name'], $in['role_id'] ?: null, $in['template'], $in['source'], $in['reply'], $people, (int) Auth::user()['id']);
        Http::flash('ok', 'List added: ' . count($people) . ' ' . (count($people) === 1 ? 'person' : 'people') . ' read. Nothing has been sent.');
        Http::redirect("/whatsapp/lists/$id");
    }

    private function list(int $id): array
    {
        Auth::requireOwner();
        return (new WaLists($this->app))->find($id) ?? Http::abort(404);
    }

    public function show(int $id): never
    {
        $list = $this->list($id);
        $L = new WaLists($this->app);
        $n = max(1, min(WaLists::BATCH_MAX, (int) ($_GET['n'] ?? WaLists::BATCH)));
        $next = $L->next($list, $n);
        $W = new WaBridge($this->app);
        $this->view('whatsapp/list', ['title' => $list['name'] . ' · WhatsApp list', 'list' => $list, 'n' => $n, 'next' => $next, 'people' => $L->people($id),
            'template' => $L->templates()[$list['template']] ?? null, 'waiting' => $L->waiting($id), 'goesAt' => WaLists::goesAt(), 'live' => $W->live()]);
    }

    public function send(int $id): never
    {
        $list = $this->list($id);
        [$n, $err] = (new WaLists($this->app))->sendBatch($list, (array) ($_POST['p'] ?? []), (int) Auth::user()['id']);
        $at = strtotime(WaLists::goesAt());
        Http::flash($err ? 'error' : 'ok', $err ?? "$n " . ($n === 1 ? 'message is' : 'messages are') . ' going out ' . ($at > time() + 60 ? 'on ' . date('j M', $at) . ' from ' . date('g:i a', $at) : 'over the next few minutes') . '.');
        Http::redirect("/whatsapp/lists/$id");
    }

    public function cancel(int $id): never
    {
        $this->list($id);
        $n = (new WaLists($this->app))->cancelWaiting($id);
        Http::flash($n ? 'ok' : 'info', $n ? "Stopped. $n not sent; they are ready again." : 'Nothing was waiting: everything has already gone.');
        Http::redirect("/whatsapp/lists/$id");
    }

    public function delete(int $id): never
    {
        $this->list($id);
        (new WaLists($this->app))->delete($id);
        Http::flash('ok', 'List deleted, with its names and numbers. Anyone who replied STOP or Not interested still gets nothing from a list.');
        Http::redirect('/whatsapp/lists');
    }
}
