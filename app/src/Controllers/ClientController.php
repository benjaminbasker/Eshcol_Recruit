<?php
declare(strict_types=1);

namespace Eshcol\Ats\Controllers;

use Eshcol\Ats\Audit;
use Eshcol\Ats\Auth;
use Eshcol\Ats\Http;

final class ClientController extends Controller
{
    public function index(): never
    {
        $clients = $this->db->all("
            SELECT c.*, COUNT(r.id) AS roles_total, SUM(r.status = 'open') AS roles_open,
                   (SELECT name FROM client_contacts cc WHERE cc.client_id = c.id ORDER BY cc.id LIMIT 1) AS contact
            FROM clients c LEFT JOIN roles r ON r.client_id = c.id
            GROUP BY c.id ORDER BY c.is_active DESC, c.name");
        $this->view('clients/index', ['title' => 'Clients', 'clients' => $clients]);
    }

    public function create(): never
    {
        $this->view('clients/form', ['title' => 'New client', 'client' => [], 'contact' => [], 'errors' => []]);
    }

    public function store(): never
    {
        [$data, $contact, $errors] = $this->validate();
        if ($errors) {
            $this->view('clients/form', ['title' => 'New client', 'client' => $data, 'contact' => $contact, 'errors' => $errors]);
        }
        $data['created_by'] = Auth::user()['id'];
        $id = $this->db->insert('clients', $data);
        if ($contact['name']) {
            $this->db->insert('client_contacts', $contact + ['client_id' => $id]);
        }
        Audit::log('client_created', 'client', $id);
        $logoProblem = $this->saveLogo((int) $id);
        Http::flash($logoProblem ? 'error' : 'ok', $logoProblem ? 'Client added, but the logo was not saved: ' . $logoProblem : 'Client added.');
        Http::redirect("/clients/$id");
    }

    public function show(int $id): never
    {
        $client = $this->findOr404('clients', $id);
        $contacts = $this->db->all('SELECT * FROM client_contacts WHERE client_id = ? ORDER BY id', [$id]);
        $roles = $this->db->all('SELECT r.*, (SELECT COUNT(*) FROM applications a WHERE a.role_id = r.id) AS cvs FROM roles r WHERE client_id = ? ORDER BY status = \'open\' DESC, created_at DESC', [$id]);
        // Offers and joiners for this client, with the offer details (1 Dec 2026). Money is the owner's only.
        $placements = (Auth::user()['role'] ?? '') === 'owner' ? $this->db->all('SELECT p.*, r.title, r.code FROM placements p JOIN roles r ON r.id = p.role_id WHERE p.client_id = ? ORDER BY FIELD(p.status, "offer", "joined", "left", "withdrew"), COALESCE(p.joined_on, p.expected_join, p.offer_date) DESC', [$id]) : [];
        $this->view('clients/show', ['title' => $client['name'], 'client' => $client, 'contacts' => $contacts, 'roles' => $roles, 'placements' => $placements,
            'docs' => (new \Eshcol\Ats\Services\Documents($this->app))->for('client', $id),
            'facts' => $this->facts($id, $client),
            // The client agreement (5 Dec 2026), the owner's only.
            'agreements' => (Auth::user()['role'] ?? '') === 'owner' ? (new \Eshcol\Ats\Services\ClientAgreements($this->app))->forClient($id) : null]);
    }

    /** Facts for candidates on all this client's positions (12 Dec 2026). Not for Eshcol itself; empty before update 110. */
    private function facts(int $id, array $client): ?array
    {
        if (!empty($client['is_self'])) {
            return null;
        }
        try {
            return ['scope' => 'client', 'id' => $id, 'own' => (new \Eshcol\Ats\Services\CandidateFacts($this->app))->list('client', $id)];
        } catch (\PDOException) {
            return null;
        }
    }

    public function edit(int $id): never
    {
        $client = $this->findOr404('clients', $id);
        $contact = $this->db->one('SELECT * FROM client_contacts WHERE client_id = ? ORDER BY id LIMIT 1', [$id]) ?? [];
        $this->view('clients/form', ['title' => 'Edit ' . $client['name'], 'client' => $client, 'contact' => $contact, 'errors' => []]);
    }

    public function update(int $id): never
    {
        $this->findOr404('clients', $id);
        [$data, $contact, $errors] = $this->validate();
        if ($errors) {
            $this->view('clients/form', ['title' => 'Edit client', 'client' => $data + ['id' => $id], 'contact' => $contact, 'errors' => $errors]);
        }
        $data['is_active'] = isset($_POST['is_active']) ? 1 : 0;
        $this->db->update('clients', $data, $id);
        $first = $this->db->col('SELECT id FROM client_contacts WHERE client_id = ? ORDER BY id LIMIT 1', [$id]);
        if ($contact['name']) {
            $first ? $this->db->update('client_contacts', $contact, (int) $first) : $this->db->insert('client_contacts', $contact + ['client_id' => $id]);
        }
        Audit::log('client_updated', 'client', $id);
        $logoProblem = $this->saveLogo($id);
        Http::flash($logoProblem ? 'error' : 'ok', $logoProblem ? 'Client updated, but the logo was not saved: ' . $logoProblem : 'Client updated.');
        Http::redirect("/clients/$id");
    }

    public function logo(int $id): never
    {
        (new \Eshcol\Ats\Services\ClientLogos($this->app))->send($id);
    }

    /** Another contact at the client (for the client portal, or simply on file). */
    public function addContact(int $id): never
    {
        $this->findOr404('clients', $id);
        $r = (new \Eshcol\Ats\Services\ClientPortal($this->app))->addContact($id, (string) ($_POST['name'] ?? ''), (string) ($_POST['email'] ?? ''), $this->str('designation', 120), $this->str('phone', 30));
        Http::flash(is_string($r) ? 'error' : 'ok', is_string($r) ? $r : 'Contact added. Use "Give portal access" to send them the invitation.');
        Http::redirect("/clients/$id#portal");
    }

    /** Client portal access for one contact: invite (or send a fresh link), or take access away. Owners only. */
    public function portalAccess(int $id, int $cid): never
    {
        $u = \Eshcol\Ats\Auth::requireOwner();
        $this->findOr404('clients', $id);
        $c = $this->db->one('SELECT * FROM client_contacts WHERE id = ? AND client_id = ?', [$cid, $id]);
        $c || Http::abort(404);
        $portal = new \Eshcol\Ats\Services\ClientPortal($this->app);
        // "See what they see" (20 Nov 2026): a 2-hour, read-only look at the portal as this contact; nothing pressed there is saved.
        if (($_POST['action'] ?? '') === 'preview') {
            $session = $portal->previewSession($cid, (int) $u['id'], (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
            $session || Http::abort(404);
            setcookie(Http::cookieName($this->app, 'eshcol_cp_'), $session, ['expires' => time() + \Eshcol\Ats\Services\ClientPortal::PREVIEW_HOURS * 3600, 'path' => '/', 'secure' => !$this->app->isLocal(), 'httponly' => true, 'samesite' => 'Lax']);
            Http::redirect('/portal');
        }
        // A contact added by mistake (30 Dec 2026): never the main contact, one with portal access, or one a position emails.
        if (($_POST['action'] ?? '') === 'delete') {
            $main = (int) $this->db->col('SELECT id FROM client_contacts WHERE client_id = ? ORDER BY id LIMIT 1', [$id]);
            $used = (new \Eshcol\Ats\Services\RoleContacts($this->app))->usedBy($cid, $id);
            $why = match (true) {
                $cid === $main => 'is the main contact. Edit the client to change them',
                !empty($c['portal_access']) => 'has access to the client portal. Remove the access first',
                $used !== [] => 'gets the emails for ' . implode(', ', $used) . '. Change that on the position first',
                default => null,
            };
            if ($why === null) {
                $this->db->run('DELETE FROM client_contacts WHERE id = ?', [$cid]);
                Audit::log('client_contact_removed', 'client', $id, ['contact' => $cid]);
            }
            Http::flash($why ? 'error' : 'ok', $c['name'] . ($why ? " $why." : ' is removed from the contacts.'));
            Http::redirect("/clients/$id#portal");
        }
        if (($_POST['action'] ?? '') === 'revoke') {
            $portal->revoke($cid);
            Http::flash('ok', $c['name'] . ' no longer has access to the client portal. Any sign-in of theirs has ended.');
        } else {
            $problem = $portal->invite($cid, (int) $u['id']);
            Http::flash($problem ? 'error' : 'ok', $problem ?: 'Invitation sent to ' . $c['email'] . '. The link in it works for ' . \Eshcol\Ats\Services\ClientPortal::INVITE_DAYS . ' days; after that they sign in with their email and a 6-digit code we email them.');
        }
        Http::redirect("/clients/$id#portal");
    }

    private function saveLogo(int $id): ?string
    {
        $logos = new \Eshcol\Ats\Services\ClientLogos($this->app);
        if (!empty($_FILES['logo']['name'])) {
            return $logos->save($id, $_FILES['logo']);
        }
        if (isset($_POST['remove_logo'])) {
            $logos->remove($id);
        }
        return null;
    }

    private function validate(): array
    {
        $data = [
            'name' => $this->str('name', 160),
            'legal_name' => $this->str('legal_name', 200),
            'website' => ($w = $this->str('website', 255)) && !preg_match('#^https?://#i', $w) ? 'https://' . $w : $w,
            'interview_address' => $this->str('interview_address', 1000),
            'maps_url' => $this->str('maps_url', 1000),
            'interview_note' => $this->str('interview_note', 2000), // a note for the in-person letter and reminder (22 Dec 2026)
            'batch_interviews' => !empty($_POST['batch_interviews']) ? 1 : 0, // several candidates at one time (22 Dec 2026)
            'work_start' => preg_match('/^\d{2}:\d{2}$/', (string) ($_POST['work_start'] ?? '')) ? $_POST['work_start'] : null,
            'work_end' => preg_match('/^\d{2}:\d{2}$/', (string) ($_POST['work_end'] ?? '')) ? $_POST['work_end'] : null,
            'meeting_link' => ($m = $this->str('meeting_link', 255)) && !preg_match('#^https?://#i', $m) ? 'https://' . $m : $m,
            'billing_address' => $this->str('billing_address', 2000),
            'gstin' => ($g = $this->str('gstin', 20)) ? strtoupper($g) : null,
            'fee_type' => in_array($_POST['fee_type'] ?? '', ['percent', 'fixed'], true) ? $_POST['fee_type'] : null,
            'fee_value' => $this->num('fee_value'),
            'payment_terms_days' => ($v = $this->num('payment_terms_days')) !== null ? (int) $v : null,
            'replacement_days' => ($v = $this->num('replacement_days')) !== null ? (int) $v : null,
            'fee_protection_months' => ($v = $this->num('fee_protection_months')) !== null && $v >= 1 ? min(60, (int) $v) : null,
            'replacement_timeline' => $this->str('replacement_timeline', 160),
            'notes' => $this->str('notes', 5000),
        ];
        $contact = [
            'name' => $this->str('contact_name', 120),
            'email' => $this->str('contact_email', 190),
            'phone' => $this->str('contact_phone', 30),
            'designation' => $this->str('contact_designation', 120),
        ];
        $errors = [];
        if (!$data['name']) {
            $errors['name'] = 'Give the client a name.';
        }
        if ($data['gstin'] && !preg_match('/^\d{2}[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/', $data['gstin'])) {
            $errors['gstin'] = 'That GSTIN does not look right (15 characters, e.g. 22AAAAA0000A1Z5).';
        }
        foreach (['website', 'maps_url', 'meeting_link'] as $k) {
            if ($data[$k] && !filter_var($data[$k], FILTER_VALIDATE_URL)) {
                $errors[$k] = 'That link does not look right. Copy it again from the browser address bar.';
            }
        }
        if ($contact['email'] && !filter_var($contact['email'], FILTER_VALIDATE_EMAIL)) {
            $errors['contact_email'] = 'That email address does not look right.';
        }
        return [$data, $contact, $errors];
    }
}
