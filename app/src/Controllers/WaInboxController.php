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
        // Numbers on no candidate: only the owner sees them (a contractor sees only their own positions' people).
        $others = (Auth::user()['role'] ?? '') === 'owner' ? (new \Eshcol\Ats\Services\WaInbox($this->app))->unknownSenders(30) : [];
        $this->view('whatsapp/index', ['title' => 'WhatsApp', 'rows' => (new CandidateMessages($this->app))->inbox(150, 'whatsapp'), 'others' => $others]);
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
