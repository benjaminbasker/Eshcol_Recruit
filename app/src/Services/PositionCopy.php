<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;
use Eshcol\Ats\Audit;

/**
 * A new position made as a copy of an open one: its details, requirements and screening questions, with some fields
 * changed. Used once on 15 Dec 2026 for HINE's "Trainee Technicians (Experienced)" (B.E. 2+ years, Diploma 5+ years),
 * beside "Trainee Technicians (Freshers)" (B.E. 0 to 2 years, Diploma 3 to 5 years).
 */
final class PositionCopy
{
    /** Columns never copied: the new position gets its own. */
    private const SKIP = ['id', 'code', 'created_at', 'updated_at', 'closed_at', 'filled_at'];

    public function __construct(private readonly App $app)
    {
    }

    /** The new position's id. $set overrides copied fields. */
    public function copy(int $fromId, array $set): int
    {
        $db = $this->app->db;
        $from = $db->one('SELECT * FROM roles WHERE id = ?', [$fromId]);
        if (!$from) {
            throw new \RuntimeException("No position $fromId to copy.");
        }
        return $db->tx(function () use ($db, $from, $set, $fromId) {
            $row = array_diff_key($from, array_flip(self::SKIP));
            $row = array_merge($row, $set);
            $id = $db->insert('roles', $row);
            $client = (string) $db->col('SELECT name FROM clients WHERE id = ?', [$row['client_id']]);
            $prefix = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $client), 0, 3)) ?: 'ROL';
            $db->update('roles', ['code' => sprintf('%s-%04d', $prefix, $id)], $id);
            foreach ($db->all('SELECT kind, value, sort FROM role_criteria WHERE role_id = ? ORDER BY sort, id', [$fromId]) as $c) {
                $db->insert('role_criteria', $c + ['role_id' => $id]);
            }
            foreach ($db->all('SELECT sort, kind, prompt, options, flag_answers FROM role_questions WHERE role_id = ? ORDER BY sort, id', [$fromId]) as $q) {
                $db->insert('role_questions', $q + ['role_id' => $id]);
            }
            Audit::log('role_created', 'role', $id, ['copied_from' => $fromId]);
            return $id;
        });
    }

    /**
     * Once (15 Dec 2026, his rule "all others fall in the lower category"): the freshers' position takes B.E. 0 to 2
     * years and Diploma 3 to 5 years, so it meets the experienced position (B.E. 2+, Diploma 5+) with no gap. It had
     * B.E. 0 to 0.5 and Diploma 3 to 7 since 6 Dec. Its candidates are scored again and checked against the open
     * positions, so those with more experience are put on the experienced one. Returns the position id, or null.
     */
    public function hineFreshersWindows(): ?int
    {
        $db = $this->app->db;
        $fresh = $db->one("SELECT r.* FROM roles r JOIN clients c ON c.id = r.client_id
            WHERE c.name LIKE 'HINE%' AND r.is_pool = 0 AND r.status = 'open' AND r.title LIKE 'Trainee Technicians%Freshers%' ORDER BY r.id LIMIT 1");
        if (!$fresh) {
            return null;
        }
        $id = (int) $fresh['id'];
        $db->update('roles', ['exp_by_qual' => json_encode(['degree' => [0, 2], 'diploma' => [3, 5]]), 'exp_min' => 0, 'exp_max' => 5, 'must_any' => 1], $id);
        Audit::log('role_updated', 'role', $id, ['why' => 'freshers windows 15 Dec 2026', 'was' => ['exp_by_qual' => $fresh['exp_by_qual'], 'exp_min' => $fresh['exp_min'], 'exp_max' => $fresh['exp_max']]]);
        $imp = new CandidateImporter($this->app);
        $router = new RoleRouter($this->app);
        $owner = (int) $db->col("SELECT id FROM users WHERE role = 'owner' ORDER BY id LIMIT 1");
        foreach ($db->all('SELECT id, candidate_id FROM applications WHERE role_id = ?', [$id]) as $a) {
            $imp->scoreApplication((int) $a['id']);
            if ($owner) {
                $router->route((int) $a['candidate_id'], null, $owner);
            }
        }
        return $id;
    }

    /**
     * Once (29 Dec 2026, his figures): experienced = B.E. 2 years or more, Diploma 4 to 5 years; everyone below that is a
     * fresher (B.E. up to 2, Diploma below 4), so nobody falls between the two. Both job descriptions say the same.
     * Everyone on either position is scored and sorted again, and those the old Diploma minimum of 3 years screened out
     * are looked at again. Returns [position ids, brought back].
     * @return array{0: list<int>, 1: int}
     */
    public function hineWindows20261229(): array
    {
        $db = $this->app->db;
        $sets = [
            '%(Freshers)%' => [['degree' => [0, 2], 'diploma' => [0, 4]], 0, 4,
                'Who can apply: B.E. / B.Tech freshers or up to 2 years; Diploma freshers or below 4 years.'],
            '%(Experienced)%' => [['degree' => [2, 30], 'diploma' => [4, 5]], 2, 30,
                'Who can apply: B.E. / B.Tech with 2 years of experience or more; Diploma with 4 to 5 years of experience.'],
        ];
        $ids = [];
        $clientId = 0;
        foreach ($sets as $title => [$win, $min, $max, $who]) {
            $r = $db->one("SELECT r.* FROM roles r JOIN clients c ON c.id = r.client_id
                WHERE c.name LIKE 'HINE%' AND r.is_pool = 0 AND r.status = 'open' AND r.title LIKE 'Trainee Technicians%' AND r.title LIKE ? ORDER BY r.id LIMIT 1", [$title]);
            if (!$r) {
                continue;
            }
            $jd = (string) $r['jd_text'];
            $jd = preg_replace('/Who can apply:.*?(?=\s*Branches:)/su', $who, $jd, 1) ?? $jd;
            $db->update('roles', ['exp_by_qual' => json_encode($win), 'exp_min' => $min, 'exp_max' => $max, 'jd_text' => $jd], (int) $r['id']);
            Audit::log('role_updated', 'role', (int) $r['id'], ['why' => 'experience windows 29 Dec 2026',
                'was' => ['exp_by_qual' => $r['exp_by_qual'], 'exp_min' => $r['exp_min'], 'exp_max' => $r['exp_max'], 'jd_text' => $r['jd_text']]]);
            $ids[] = (int) $r['id'];
            $clientId = (int) $r['client_id'];
        }
        $owner = (int) $db->col("SELECT id FROM users WHERE role = 'owner' ORDER BY id LIMIT 1");
        if (!$ids) {
            return [[], 0];
        }
        $in = implode(',', $ids);
        $imp = new CandidateImporter($this->app);
        foreach ($db->all("SELECT id FROM applications WHERE role_id IN ($in)") as $a) {
            $imp->scoreApplication((int) $a['id']);
        }
        if (!$owner) {
            return [$ids, 0];
        }
        $router = new RoleRouter($this->app);
        foreach ($db->all("SELECT DISTINCT candidate_id FROM applications WHERE role_id IN ($in)") as $a) {
            $router->route((int) $a['candidate_id'], null, $owner);
        }
        [$back] = (new BestFit($this->app))->recheckClient($clientId, $owner, 'the experience ranges of 29 Dec 2026');
        return [$ids, $back];
    }

    /**
     * Once (15 Dec 2026): HINE's experienced trainee position, beside the freshers' one. Returns the new id, or null when
     * it already exists or the freshers' position isn't open. The candidates on the freshers' position are then checked
     * against it, so those with the experience are added.
     */
    public function hineExperienced(): ?int
    {
        $db = $this->app->db;
        $fresh = $db->one("SELECT r.* FROM roles r JOIN clients c ON c.id = r.client_id
            WHERE c.name LIKE 'HINE%' AND r.is_pool = 0 AND r.status = 'open' AND r.title LIKE 'Trainee Technicians%Freshers%' ORDER BY r.id LIMIT 1");
        if (!$fresh || $db->col("SELECT 1 FROM settings WHERE k = 'hine_experienced_20261215'")) {
            return null;
        }
        $db->run("INSERT INTO settings (k, v) VALUES ('hine_experienced_20261215', NOW()) ON DUPLICATE KEY UPDATE v = NOW()");
        $who = 'Who can apply: B.E. / B.Tech with 2 years of experience or more; Diploma with 5 years of experience or more.';
        $measures = ['exp_min' => 2, 'exp_max' => 30, 'exp_by_qual' => json_encode(['degree' => [2, 30], 'diploma' => [5, 30]]), 'must_any' => 1];
        $old = $db->one("SELECT * FROM roles WHERE client_id = ? AND is_pool = 0 AND title LIKE '%(Experienced)%' AND status IN ('open','draft','on_hold') ORDER BY id LIMIT 1", [$fresh['client_id']]);
        if ($old) {
            // Already there (HIN-0270, a draft): opened with the new measures rather than made twice.
            $jd = (string) $old['jd_text'];
            $jd = preg_replace('/Who can apply:.*?years\./su', $who, $jd, 1) ?? $jd;
            $id = (int) $old['id'];
            $db->update('roles', $measures + ['jd_text' => $jd, 'status' => 'open', 'opened_at' => $old['opened_at'] ?: date('Y-m-d')], $id);
            Audit::log('role_updated', 'role', $id, ['why' => 'experienced windows 15 Dec 2026', 'status_was' => $old['status']]);
        } else {
            $jd = (string) $fresh['jd_text'];
            $jd = preg_replace('/Fresh Engineering Graduates/u', 'Experienced Engineers and Diploma Holders', $jd, 1) ?? $jd;
            $jd = preg_replace('/Who can apply:.*?years\./su', $who, $jd, 1) ?? $jd;
            $id = $this->copy((int) $fresh['id'], $measures + [
                'title' => 'Trainee Technicians (Experienced)', 'jd_text' => $jd, 'status' => 'open', 'positions' => 1, 'opened_at' => date('Y-m-d'),
            ]);
        }
        $owner = (int) $db->col("SELECT id FROM users WHERE role = 'owner' ORDER BY id LIMIT 1");
        if ($owner) {
            $router = new RoleRouter($this->app);
            foreach ($db->all('SELECT DISTINCT candidate_id FROM applications WHERE role_id = ?', [(int) $fresh['id']]) as $a) {
                $router->route((int) $a['candidate_id'], null, $owner);
            }
        }
        return $id;
    }
}
