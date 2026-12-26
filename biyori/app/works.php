<?php
declare(strict_types=1);

namespace Biyori;

/** Public display allowlist; imported descriptions and episode metadata stay in admin/DB. */
/** One work per card, even when it has multiple visible sources. */
function public_works(\PDO $pdo): array
{
    $statement = $pdo->prepare('SELECT w.id, w.title, w.status, ws.id AS source_id, s.name AS service_name FROM works w INNER JOIN work_sources ws ON ws.work_id = w.id INNER JOIN services s ON s.id = ws.service_id WHERE w.is_visible = :work_visible AND ws.is_visible = :source_visible AND s.is_active = :service_active ORDER BY w.id DESC, ws.id ASC');
    $statement->execute(['work_visible' => 1, 'source_visible' => 1, 'service_active' => 1]);
    $works = [];
    foreach ($statement->fetchAll() as $row) {
        $id = (string) $row['id'];
        if (!isset($works[$id])) {
            $works[$id] = ['id' => $id, 'title' => $row['title'], 'status' => $row['status'], 'authors' => [], 'sources' => []];
        }
        $works[$id]['sources'][] = [
            'id' => (string) $row['source_id'], 'service_name' => $row['service_name'],
        ];
    }
    if ($works === []) {
        return [];
    }
    $statement = $pdo->prepare('SELECT wc.work_id, c.name, r.name AS role_name FROM work_creators wc INNER JOIN creators c ON c.id = wc.creator_id INNER JOIN roles r ON r.id = wc.role_id INNER JOIN works w ON w.id = wc.work_id WHERE w.is_visible = :work_visible AND EXISTS (SELECT 1 FROM work_sources ws INNER JOIN services s ON s.id = ws.service_id WHERE ws.work_id = w.id AND ws.is_visible = :source_visible AND s.is_active = :service_active) ORDER BY wc.work_id ASC, wc.sort_order ASC, r.sort_order ASC, wc.id ASC');
    $statement->execute(['work_visible' => 1, 'source_visible' => 1, 'service_active' => 1]);
    foreach ($statement->fetchAll() as $author) {
        if (isset($works[$author['work_id']])) {
            $works[$author['work_id']]['authors'][] = ['name' => $author['name'], 'role_name' => $author['role_name']];
        }
    }
    return array_values($works);
}

function public_work(\PDO $pdo, string $workId): ?array
{
    $statement = $pdo->prepare('SELECT w.id, w.title, w.status FROM works w WHERE w.id = :work_id AND w.is_visible = :work_visible AND EXISTS (SELECT 1 FROM work_sources ws INNER JOIN services s ON s.id = ws.service_id WHERE ws.work_id = w.id AND ws.is_visible = :source_visible AND s.is_active = :service_active)');
    $statement->execute(['work_id' => $workId, 'work_visible' => 1, 'source_visible' => 1, 'service_active' => 1]);
    $work = $statement->fetch();
    if ($work === false) {
        return null;
    }
    $work['id'] = (string) $work['id'];
    $statement = $pdo->prepare('SELECT c.name, r.name AS role_name FROM work_creators wc INNER JOIN creators c ON c.id = wc.creator_id INNER JOIN roles r ON r.id = wc.role_id WHERE wc.work_id = :work_id ORDER BY wc.sort_order ASC, r.sort_order ASC, wc.id ASC');
    $statement->execute(['work_id' => $workId]);
    $work['authors'] = $statement->fetchAll();
    $statement = $pdo->prepare('SELECT ws.id, ws.source_url AS official_url, s.name AS service_name FROM work_sources ws INNER JOIN services s ON s.id = ws.service_id WHERE ws.work_id = :work_id AND ws.is_visible = :source_visible AND s.is_active = :service_active ORDER BY ws.id ASC');
    $statement->execute(['work_id' => $workId, 'source_visible' => 1, 'service_active' => 1]);
    $work['sources'] = $statement->fetchAll();
    // A source can be hidden between reads; never render a detail without a visible source.
    if ($work['sources'] === []) {
        return null;
    }
    return $work;
}
