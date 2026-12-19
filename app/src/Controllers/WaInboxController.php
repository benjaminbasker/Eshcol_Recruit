<?php
declare(strict_types=1);

namespace Eshcol\Ats\Controllers;

use Eshcol\Ats\Auth;
use Eshcol\Ats\Http;
use Eshcol\Ats\Services\CandidateMessages;
use Eshcol\Ats\Services\WaChat;

/** The WhatsApp menu (1 Dec 2026): conversations, and a simple chat per candidate. Email has its own inbox. */
final class WaInboxController extends Controller
{
    public function index(): never
    {
        // 19 Dec 2026: the last 3 days first; "See more" steps to 7, 15, 30 days, then all. Unread always shows.
        $days = CandidateMessages::period($_GET['days'] ?? 3);
        [$rows, $olderRows] = CandidateMessages::withinDays((new CandidateMessages($this->app))->inbox($days === 0 ? 3000 : 600, 'whatsapp'), $days, 'received_at', 'unread');
        // Numbers on no candidate: only the owner sees them (a contractor sees only their own positions' people).
        [$others, $olderOthers] = (Auth::user()['role'] ?? '') === 'owner' ? CandidateMessages::withinDays((new \Eshcol\Ats\Services\WaInbox($this->app))->unknownSenders(366), $days, 'last_at') : [[], 0];
        $this->view('whatsapp/index', ['title' => 'WhatsApp', 'rows' => $rows, 'others' => $others, 'days' => $days, 'next' => CandidateMessages::nextPeriod($days),
            'older_rows' => $olderRows, 'older_others' => $olderOthers]);
    }

    /** "Mark ticked as read" and "Mark all as read" (7 Dec 2026). Back to this page, where he was. */
    public function markRead(): never
    {
        $all = !empty($_POST['all']);
        $ids = array_map('intval', (array) ($_POST['c'] ?? []));
        if (!$all && !$ids) {
            Http::flash('error', 'Tick the conversations to mark as read, or use Mark all as read.');
            Http::redirect('/whatsapp' . (CandidateMessages::period($_POST['days'] ?? 3) !== 3 ? '?days=' . CandidateMessages::period($_POST['days'] ?? 3) : ''));
        }
        $M = new CandidateMessages($this->app);
        Http::flash('ok', CandidateMessages::readMessage($all ? $M->markAllRead('whatsapp') : $M->markReadMany($ids, 'whatsapp'), $all));
        Http::redirect('/whatsapp' . (CandidateMessages::period($_POST['days'] ?? 3) !== 3 ? '?days=' . CandidateMessages::period($_POST['days'] ?? 3) : ''));
    }

    public function chat(int $id): never
    {
        $c = $this->findOr404('candidates', $id);
        if (!\Eshcol\Ats\Access::allows(Auth::user(), 'candidate', $id)) {
            Http::abort(403);
        }
        $W = new WaChat($this->app);
        $items = $W->conversation($id);
        (new CandidateMessages($this->app))->markRead($id, 'whatsapp');
        $this->view('whatsapp/chat', ['title' => ($c['full_name'] ?: 'Candidate') . ' · WhatsApp', 'c' => $c, 'items' => $items, 'open' => $W->open($id), 'lastIn' => $W->lastIn($id)]);
    }

    public function send(int $id): never
    {
        $this->findOr404('candidates', $id);
        if (!\Eshcol\Ats\Access::allows(Auth::user(), 'candidate', $id)) {
            Http::abort(403);
        }
        $err = (new WaChat($this->app))->send($id, (int) Auth::user()['id'], (string) ($_POST['text'] ?? ''));
        if ($err) {
            $_SESSION['wa_draft'][$id] = (string) ($_POST['text'] ?? '');
        }
        Http::flash($err ? 'error' : 'ok', $err ?? 'Sent on WhatsApp.');
        // Sent from the WhatsApp part of their page (4 Dec 2026): back there.
        Http::redirect(($_POST['from'] ?? '') === 'candidate' ? "/candidates/$id#tab-whatsapp" : "/whatsapp/$id#bottom");
    }
}
