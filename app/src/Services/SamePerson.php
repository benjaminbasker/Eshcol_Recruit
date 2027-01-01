<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;
use Eshcol\Ats\Audit;

/**
 * One person, one profile (1 Jan 2027). The import matches a CV to someone on file by email or mobile. A CV sent as a
 * picture has no text yet, so nothing matches and a new profile is made. This looks again once Claude has read it:
 *  - the same email, or the same mobile, AND the same name, AND a new profile nobody has worked on: joined by itself;
 *  - anything less certain (a family sharing a mobile, two profiles with their own history): you are asked, on
 *    Candidates › On file twice. "Different people" is remembered.
 * Joining moves the CVs, messages and notes to the profile that stays, then removes the empty one. It can't be undone,
 * which is why a doubt always means asking. The old reference keeps opening the right person (candidate_joined).
 */
final class SamePerson
{
    /** Stages where nobody has decided anything about the person yet. Any other stage is history worth keeping. */
    private const EARLY = ['Waiting for their details', 'Under Eshcol review', 'Future requirement', 'Also fits (backup)',
        "Awaiting candidate's reply", 'No response from candidate', 'Rejected: insufficient information'];
    /** Moved row by row to the profile that stays. */
    private const MOVE = ['cv_files', 'cv_ai_reads', 'cv_ai_reports', 'candidate_messages', 'auto_answers', 'answer_trials', 'auto_changes', 'consents',
        'cv_requests', 'email_events', 'email_queue', 'dictionary_suggestions', 'upload_items', 'whatsapp_inbox', 'whatsapp_queue', 'wa_auto_replies', 'hrms_exits', 'client_rejections'];
    /** One row per person and position (or skill): moved unless the one that stays already has it. */
    private const MOVE_IF_NEW = ['candidate_skills', 'candidate_titles', 'acknowledgements', 'role_suggestions', 'web_answers'];

    public function __construct(private readonly App $app)
    {
    }

    /** The words of a name that count: lower case, no titles, initials apart. The third is the long words run together, as written. @return array{0: list<string>, 1: list<string>, 2: string} */
    private static function words(?string $name): array
    {
        $w = preg_split('/[^\p{L}]+/u', mb_strtolower((string) $name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $w = array_values(array_diff($w, ['mr', 'mrs', 'ms', 'dr', 'er']));
        $long = array_values(array_unique(array_filter($w, fn ($x) => mb_strlen($x) > 2)));
        $joined = implode('', $long);
        sort($long);
        return [$long, array_values(array_filter($w, fn ($x) => mb_strlen($x) === 1)), $joined];
    }

    /** 'same' (every word the same, initials not against it), 'close' (one name is part of the other), or 'no'. Pure. */
    public static function names(?string $a, ?string $b): string
    {
        [$x, $xi, $xj] = self::words($a);
        [$y, $yi, $yj] = self::words($b);
        if (!$x || !$y) {
            return 'no';
        }
        if ($x === $y || $xj === $yj) {
            return $xi && $yi && !array_intersect($xi, $yi) ? 'close' : 'same'; // "Ravi K" and "Ravi S" may be two people
        }
        [$small, $big] = count($x) <= count($y) ? [$x, $y] : [$y, $x];
        return array_diff($small, $big) ? 'no' : 'close';
    }

    /** What is known of someone's email and mobile: their profile, and Claude's reading of their latest CV. */
    private function contact(array $c): array
    {
        $r = $this->app->db->one("SELECT fields FROM cv_ai_reads WHERE candidate_id = ? AND status = 'done' ORDER BY cv_file_id DESC, id DESC LIMIT 1", [$c['id']]);
        $f = $r ? (new AiReading($this->app))->clean(json_decode((string) $r['fields'], true) ?: []) : [];
        return [
            array_values(array_unique(array_filter([(string) $c['email_norm'], mb_strtolower((string) ($f['email'] ?? ''))]))),
            array_values(array_unique(array_filter([(string) $c['phone_norm'], (string) FieldExtractor::normalisePhone((string) ($f['phone'] ?? ''))]))),
            (string) ($c['full_name'] ?: ($f['full_name'] ?? '')),
        ];
    }

    /** Everyone else on file with their email or mobile. @return list<array{c: array, email: bool, phone: bool, name: string}> */
    public function others(int $candidateId): array
    {
        $db = $this->app->db;
        $c = $db->one('SELECT * FROM candidates WHERE id = ?', [$candidateId]);
        if (!$c || $c['removal_requested_at']) {
            return [];
        }
        [$emails, $phones, $name] = $this->contact($c);
        $out = [];
        foreach (['email' => $emails, 'phone' => $phones] as $k => $vals) {
            foreach ($vals as $v) {
                foreach ($db->all("SELECT * FROM candidates WHERE {$k}_norm = ? AND id <> ? AND removal_requested_at IS NULL", [$v, $candidateId]) as $o) {
                    $out[$o['id']] ??= ['c' => $o, 'email' => false, 'phone' => false, 'name' => self::names($name, $o['full_name'])];
                    $out[$o['id']][$k] = true;
                }
            }
        }
        return array_values($out);
    }

    /** True when nobody has worked on this profile: no decision, interview, answers, or details you or they entered. */
    public function untouched(int $id): bool
    {
        $db = $this->app->db;
        $c = $db->one('SELECT * FROM candidates WHERE id = ?', [$id]);
        if (!$c || !Contact::canPutForward($c) || $c['last_confirmed_at']
            || array_intersect(json_decode((string) ($c['field_sources'] ?? '{}'), true) ?: [], ['you', 'candidate'])) {
            return false;
        }
        $in = implode(',', array_fill(0, count(self::EARLY), '?'));
        if ($db->col("SELECT 1 FROM applications a JOIN stages s ON s.id = a.stage_id WHERE a.candidate_id = ? AND (s.name NOT IN ($in) OR a.override_score IS NOT NULL) LIMIT 1", [$id, ...self::EARLY])) {
            return false;
        }
        foreach (['interviews', 'shortlist_items', 'interview_feedback', 'joining_items', 'offer_approvals', 'reference_checks', 'screening_feedback', 'screening_point_feedback', 'joinings', 'placements'] as $t) {
            if ($db->col("SELECT 1 FROM $t t JOIN applications a ON a.id = t.application_id WHERE a.candidate_id = ? LIMIT 1", [$id])) {
                return false;
            }
        }
        return !$db->col("SELECT 1 FROM questionnaires WHERE candidate_id = ? AND status IN ('answered', 'declined') LIMIT 1", [$id])
            && !$db->col('SELECT 1 FROM closeouts WHERE candidate_id = ? LIMIT 1', [$id])
            && !$db->col("SELECT 1 FROM notes WHERE entity_type = 'candidate' AND entity_id = ? AND user_id IS NOT NULL LIMIT 1", [$id]);
    }

    /** Which of two stays: the one with history; with none on either side, the older. Null when both have history. @return ?array{0: int, 1: int} [stays, goes] */
    public function keeper(int $a, int $b): ?array
    {
        [$old, $new] = $a < $b ? [$a, $b] : [$b, $a];
        return $this->untouched($new) ? [$old, $new] : ($this->untouched($old) ? [$new, $old] : null);
    }

    /** Sure enough to join without asking: the same name, or one name part of the other with the same email. */
    private static function sure(array $o): bool
    {
        return $o['name'] === 'same' || ($o['name'] === 'close' && $o['email']);
    }

    /**
     * Claude has just read a CV: is this someone already on file? Joins them when sure, asks when not.
     * Returns the candidate the reading now belongs to.
     */
    public function afterReading(int $candidateId): int
    {
        $others = $this->others($candidateId);
        // More than one match (Sarpudin had two): join only when they are all surely the same person.
        foreach ($others as $o) {
            $k = self::sure($o) && count($others) === 1 && !$this->answered($candidateId, (int) $o['c']['id']) ? $this->keeper($candidateId, (int) $o['c']['id']) : null;
            if ($k && $k[1] === $candidateId) {
                $this->join($k[0], $k[1], null);
                return $k[0];
            }
            $this->ask($candidateId, $o);
        }
        return $candidateId;
    }

    private function answered(int $a, int $b): bool
    {
        return (bool) $this->app->db->col("SELECT 1 FROM same_person WHERE candidate_a = ? AND candidate_b = ? AND status = 'different'", [min($a, $b), max($a, $b)]);
    }

    private function ask(int $id, array $o): void
    {
        $x = (int) $o['c']['id'];
        $why = 'Same ' . implode(' and ', array_keys(array_filter(['email' => $o['email'], 'mobile number' => $o['phone']]))) . ($o['name'] === 'no' ? ', but a different name' : '');
        $this->app->db->run('INSERT IGNORE INTO same_person (candidate_a, candidate_b, why) VALUES (?, ?, ?)', [min($id, $x), max($id, $x), $why]);
    }

    /** Every day: people on file twice, put on the list to ask about. Nothing is joined here. Returns how many pairs are waiting. */
    public function sweep(): int
    {
        $db = $this->app->db;
        $ids = [];
        foreach (['email_norm', 'phone_norm'] as $k) {
            foreach ($db->all("SELECT c.id FROM candidates c JOIN (SELECT $k v FROM candidates WHERE $k IS NOT NULL AND $k <> '' GROUP BY $k HAVING COUNT(*) > 1) d ON d.v = c.$k") as $r) {
                $ids[(int) $r['id']] = true;
            }
        }
        // No email or no mobile on the profile, though their CV has been read: the reading may show someone we know.
        foreach ($db->all("SELECT DISTINCT c.id FROM candidates c JOIN cv_ai_reads r ON r.candidate_id = c.id AND r.status = 'done' WHERE c.email_norm IS NULL OR c.phone_norm IS NULL") as $r) {
            $ids[(int) $r['id']] = true;
        }
        foreach (array_keys($ids) as $id) {
            foreach ($this->others($id) as $o) {
                $this->ask($id, $o);
            }
        }
        return $this->waitingCount();
    }

    /** False until update 132 is applied: My day and old links must work in between. */
    private function ready(): bool
    {
        return (bool) $this->app->db->col("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'candidate_joined'");
    }

    public function waitingCount(): int
    {
        if (!$this->ready()) {
            return 0;
        }
        return (int) $this->app->db->col("SELECT COUNT(*) FROM same_person WHERE status = 'ask'");
    }

    /** The pairs to ask about. 'stays' is null when both have their own history and can't be joined here. */
    public function waiting(int $limit = 100): array
    {
        $db = $this->app->db;
        $out = [];
        foreach ($db->all("SELECT * FROM same_person WHERE status = 'ask' ORDER BY candidate_a, candidate_b LIMIT " . (int) $limit) as $p) {
            $people = [];
            foreach ([(int) $p['candidate_a'], (int) $p['candidate_b']] as $id) {
                $people[] = $db->one("SELECT c.id, c.full_name, c.current_title, c.current_company, c.location, c.created_at,
                    (SELECT GROUP_CONCAT(CONCAT(r.title, ': ', s.name) ORDER BY a.id SEPARATOR '; ') FROM applications a JOIN roles r ON r.id = a.role_id JOIN stages s ON s.id = a.stage_id WHERE a.candidate_id = c.id AND r.is_pool = 0) AS stages
                    FROM candidates c WHERE c.id = ?", [$id]);
            }
            $k = $this->keeper((int) $p['candidate_a'], (int) $p['candidate_b']);
            $out[] = ['a' => $people[0], 'b' => $people[1], 'why' => $p['why'], 'stays' => $k[0] ?? null,
                'sure' => $k && self::names($people[0]['full_name'], $people[1]['full_name']) === 'same'];
        }
        return $out;
    }

    public function different(int $a, int $b, int $userId): void
    {
        $this->app->db->run("UPDATE same_person SET status = 'different', decided_by = ? WHERE candidate_a = ? AND candidate_b = ?", [$userId, min($a, $b), max($a, $b)]);
        Audit::log('same_person_different', 'candidate', min($a, $b), ['other' => max($a, $b)]);
    }

    /** Joins a pair from the list. Returns an error, or null when done. */
    public function joinPair(int $a, int $b, int $userId): ?string
    {
        if (!$this->app->db->col("SELECT 1 FROM same_person WHERE candidate_a = ? AND candidate_b = ? AND status = 'ask'", [min($a, $b), max($a, $b)])) {
            return 'That pair is no longer on the list.';
        }
        $k = $this->keeper($a, $b);
        if (!$k) {
            return 'Both profiles have their own history, so they were not joined.';
        }
        $this->join($k[0], $k[1], $userId);
        // The newest CV decides their details, as when a new CV comes in. An older one changes nothing (supersededBy).
        $read = $this->app->db->col("SELECT id FROM cv_ai_reads WHERE candidate_id = ? AND status = 'done' ORDER BY cv_file_id DESC, id DESC LIMIT 1", [$k[0]]);
        if ($read) {
            (new AiReading($this->app))->apply((int) $read, null);
        }
        return null;
    }

    /** Moves everything of $goes to $stays, and removes the empty profile. Files stay where they are: they are theirs. */
    private function join(int $stays, int $goes, ?int $userId): void
    {
        $db = $this->app->db;
        $db->tx(function () use ($db, $stays, $goes, $userId) {
            $k = $db->one('SELECT * FROM candidates WHERE id = ? FOR UPDATE', [$stays]);
            $g = $db->one('SELECT * FROM candidates WHERE id = ? FOR UPDATE', [$goes]);
            if (!$k || !$g || $stays === $goes) {
                throw new \RuntimeException('One of the two profiles is no longer there.');
            }
            // Messages waiting to go about the second profile would repeat what the first already has. The thank-you still goes.
            $db->run("UPDATE email_queue SET status = 'cancelled', last_error = 'Joined to their other profile' WHERE candidate_id = ? AND status IN ('pending', 'held') AND kind <> 'ack'", [$goes]);
            $db->run("UPDATE whatsapp_queue SET status = 'cancelled', last_error = 'Joined to their other profile' WHERE candidate_id = ? AND status IN ('queued', 'held')", [$goes]);

            // Positions: one they applied for moves across. One Recruit added by itself goes; the profile that stays is sorted again.
            foreach ($db->all('SELECT * FROM applications WHERE candidate_id = ?', [$goes]) as $a) {
                $same = (int) $db->col('SELECT id FROM applications WHERE candidate_id = ? AND role_id = ?', [$stays, $a['role_id']]);
                if (!$same && !in_array($a['source'], ['routed', 'database'], true)) {
                    $db->update('applications', ['candidate_id' => $stays], (int) $a['id']);
                    foreach (['questionnaires', 'gap_answers', 'fit_assessments', 'suitability_checks', 'cv_requests'] as $t) {
                        $db->run("UPDATE $t SET candidate_id = ? WHERE application_id = ?", [$stays, $a['id']]);
                    }
                } elseif ($same && !$db->col("SELECT 1 FROM questionnaires WHERE application_id = ? AND status <> 'cancelled' LIMIT 1", [$same])) {
                    // They were sent a form for this position on the second profile only: its link keeps working.
                    $db->run('UPDATE questionnaires SET application_id = ?, candidate_id = ? WHERE application_id = ?', [$same, $stays, $a['id']]);
                }
            }
            foreach (self::MOVE as $t) {
                $db->run("UPDATE $t SET candidate_id = ? WHERE candidate_id = ?", [$stays, $goes]);
            }
            foreach (self::MOVE_IF_NEW as $t) {
                $db->run("UPDATE IGNORE $t SET candidate_id = ? WHERE candidate_id = ?", [$stays, $goes]);
            }
            $db->run("UPDATE cv_requests q LEFT JOIN applications a ON a.id = q.application_id AND a.candidate_id = ? SET q.application_id = a.id WHERE q.candidate_id = ?", [$stays, $stays]);
            $db->run("UPDATE notes SET entity_id = ? WHERE entity_type = 'candidate' AND entity_id = ?", [$stays, $goes]);
            foreach ($db->all('SELECT id, candidate_ids FROM mail_intake WHERE FIND_IN_SET(?, candidate_ids)', [$goes]) as $m) {
                $ids = array_unique(array_map(fn ($x) => (int) $x === $goes ? $stays : (int) $x, explode(',', (string) $m['candidate_ids'])));
                $db->update('mail_intake', ['candidate_ids' => implode(',', $ids)], (int) $m['id']);
            }

            // Only what the one that stays doesn't have: never over a detail it has.
            $ks = json_decode((string) ($k['field_sources'] ?? '{}'), true) ?: [];
            $gs = json_decode((string) ($g['field_sources'] ?? '{}'), true) ?: [];
            $set = ['last_activity_at' => max((string) $k['last_activity_at'], (string) $g['last_activity_at']) ?: null, 'purge_after' => max((string) $k['purge_after'], (string) $g['purge_after']) ?: null];
            foreach (['full_name', 'email', 'phone', 'linkedin_url', 'current_title', 'current_company', 'location', 'locality', 'qualifications'] as $f) {
                if (($k[$f] === null || $k[$f] === '') && $g[$f] !== null && $g[$f] !== '') {
                    $set[$f] = $g[$f];
                    $ks[$f] = $gs[$f] ?? 'cv';
                }
            }
            if (isset($set['full_name'])) {
                $set['first_name'] = $g['first_name'];
            }
            foreach (['email', 'phone'] as $f) {
                if (isset($set[$f])) {
                    $set["{$f}_norm"] = $g["{$f}_norm"];
                }
            }
            $set['field_sources'] = json_encode($ks);
            $db->update('candidates', $set, $stays);

            $db->run('UPDATE candidate_joined SET new_id = ? WHERE new_id = ?', [$stays, $goes]);
            $db->run('REPLACE INTO candidate_joined (old_id, new_id, user_id) VALUES (?, ?, ?)', [$goes, $stays, $userId]);
            $db->run('DELETE FROM suitability_checks WHERE candidate_id = ?', [$goes]);
            $db->run('DELETE FROM candidates WHERE id = ?', [$goes]);
            $db->run("INSERT INTO auto_changes (kind, summary, candidate_id) VALUES ('same_person', ?, ?)",
                [ref_candidate($goes) . ' was the same person: their CV, messages and notes are now on this profile.', $stays]);
            Audit::log('candidates_joined', 'candidate', $stays, ['from' => $goes, 'by' => $userId ?? 'Recruit']);
        });
        // Their category for future searches follows the newest CV.
        $cv = (int) $db->col('SELECT MAX(id) FROM cv_files WHERE candidate_id = ?', [$stays]);
        if ($cv) {
            (new Categoriser($this->app))->queue($stays, $cv);
        }
    }

    /** Where a joined profile went, for its old link. */
    public function movedTo(int $oldId): ?int
    {
        $id = $this->ready() ? $this->app->db->col('SELECT new_id FROM candidate_joined WHERE old_id = ?', [$oldId]) : null;
        return $id ? (int) $id : null;
    }
}
