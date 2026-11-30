<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;
use Eshcol\Ats\Audit;

/**
 * One message to everyone on a position (30 Nov 2026: the Trainee Technicians "full details" email).
 *
 * You choose the stages to include (and, separately, people who emailed a CV for this job but were filed in a talent
 * pool), the files to attach (the position's and the client's), and write the message with {first} where their first
 * name goes. Each person gets their own personal email from resume@ with your signature and the LinkedIn button, kept in
 * their conversation, so a reply comes back to them. People marked do not contact, who asked to be removed, or with no
 * email are always left out. The emails go out through the queue, a few a minute, not all at once.
 */
final class BulkMessage
{
    public const MAX = 400;

    public function __construct(private readonly App $app)
    {
    }

    /** People on the position by stage: [stage_id => [name, count]]. */
    public function stages(int $roleId): array
    {
        $out = [];
        foreach ($this->app->db->all('SELECT s.id, s.name, s.kind, COUNT(*) AS n FROM applications a JOIN stages s ON s.id = a.stage_id WHERE a.role_id = ? GROUP BY s.id, s.name, s.kind, s.sort ORDER BY s.sort', [$roleId]) as $r) {
            $out[(int) $r['id']] = ['name' => $r['name'], 'n' => (int) $r['n'], 'kind' => $r['kind']];
        }
        return $out;
    }

    /** The words of the job title before any bracket ("Trainee Technicians (Freshers)" -> "trainee technician"), for emailed CVs. */
    public static function jobWords(string $title): string
    {
        $t = mb_strtolower(trim((string) preg_replace('/\s*\(.*$/', '', $title)));
        return (string) preg_replace('/s$/', '', $t);
    }

    /** People who emailed a CV for this job (by its name) but are not on the position. */
    public function elsewhere(array $role): array
    {
        $w = self::jobWords((string) $role['title']);
        if (mb_strlen($w) < 5) {
            return [];
        }
        return array_map('intval', array_column($this->app->db->all('SELECT c.id FROM candidates c WHERE c.applied_for LIKE ? AND NOT EXISTS (SELECT 1 FROM applications a WHERE a.candidate_id = c.id AND a.role_id = ?)',
            ['%' . $w . '%', (int) $role['id']]), 'id'));
    }

    /** The people this would go to, after leaving out anyone who can't be written to. @return list<array> */
    public function recipients(array $role, array $stageIds, bool $elsewhere): array
    {
        $db = $this->app->db;
        $ids = [];
        $stageIds = array_values(array_filter(array_map('intval', $stageIds)));
        if ($stageIds) {
            $in = implode(',', array_fill(0, count($stageIds), '?'));
            $ids = array_map('intval', array_column($db->all("SELECT DISTINCT a.candidate_id FROM applications a WHERE a.role_id = ? AND a.stage_id IN ($in)", array_merge([(int) $role['id']], $stageIds)), 'candidate_id'));
        }
        if ($elsewhere) {
            $ids = array_merge($ids, $this->elsewhere($role));
        }
        $out = [];
        foreach (array_unique($ids) as $id) {
            $c = $db->one('SELECT * FROM candidates WHERE id = ?', [$id]);
            if ($c && !Contact::silenced($c) && filter_var((string) $c['email'], FILTER_VALIDATE_EMAIL)) {
                $out[] = $c;
            }
        }
        return array_slice($out, 0, self::MAX);
    }

    /** Files that can go with it: the position's and its client's. */
    public function docs(array $role): array
    {
        return $this->app->db->all("SELECT * FROM documents WHERE (owner_type = 'role' AND owner_id = ?) OR (owner_type = 'client' AND owner_id = ?) ORDER BY FIELD(kind, 'jd', 'company_profile', 'other'), id",
            [(int) $role['id'], (int) $role['client_id']]);
    }

    /** The message as one person will read it. */
    public static function personalise(string $body, array $c): string
    {
        $first = Questionnaires::firstName($c);
        return str_replace(['{first}', '{First}', '{First name}', '{first name}'], $first !== '' ? $first : 'Candidate', $body);
    }

    /** Send it. @return array{sent: int, skipped: int, files: int} */
    public function send(array $role, int $userId, string $subject, string $body, array $stageIds, bool $elsewhere, array $docIds): array
    {
        $docs = array_filter($this->docs($role), fn ($d) => in_array((int) $d['id'], array_map('intval', $docIds), true));
        $files = array_values(array_filter(array_map(fn ($d) => Documents::attachment($d, Documents::KINDS[$d['kind']] === 'Other' ? '' : Documents::KINDS[$d['kind']]), $docs)));
        $M = new CandidateMessages($this->app);
        $sent = $skipped = 0;
        foreach ($this->recipients($role, $stageIds, $elsewhere) as $c) {
            $r = $M->send((int) $c['id'], $userId, $subject, self::personalise($body, $c), null, [], $files, false);
            $r['ok'] ? $sent++ : $skipped++;
        }
        Audit::log('bulk_message', 'role', (int) $role['id'], ['sent' => $sent, 'skipped' => $skipped, 'stages' => $stageIds, 'elsewhere' => $elsewhere, 'files' => count($files)]);
        return ['sent' => $sent, 'skipped' => $skipped, 'files' => count($files)];
    }
}
