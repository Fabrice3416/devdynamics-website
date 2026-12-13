<?php
/**
 * Recette de l'API contre une vraie base — ECRIT DANS LA BASE.
 * Refuse tout autre serveur que la machine locale.
 *
 *     php -d upload_max_filesize=110M -d post_max_size=120M -S 127.0.0.1:8770 -t . tests/recette_routeur.php
 *     php tests/recette.php http://127.0.0.1:8770 admin@exemple.org motdepasse [dossier]
 *
 * [dossier] : celui de tests/smtp_sink.php, pour lire les e-mails envoyes
 * (newsletter). api/.env doit alors viser ce serveur d'essai.
 *
 * Attend une base neuve : structure et migrations de api/sql, un compte admin.
 */

[$script, $base, $email, $password, $sinkDir] = $argv + [null, null, null, null, null];
if (!$password || !preg_match('#^http://(127\.0\.0\.1|localhost)(:\d+)?$#', $base)) {
    fwrite(STDERR, "Usage : php tests/recette.php http://127.0.0.1:PORT email motdepasse (machine locale uniquement)\n");
    exit(2);
}

$failures = 0;
$total = 0;
function check($label, $ok, $detail = null) {
    global $failures, $total;
    clearstatcache(true);
    $total++;
    if (!$ok) {
        $failures++;
        echo " FAIL {$label}" . ($detail !== null ? ' : ' . substr(is_string($detail) ? $detail : json_encode($detail, JSON_UNESCAPED_UNICODE), 0, 300) : '') . "\n";
    }
}
function section($title) { echo "== {$title}\n"; }

$allRaw = '';
function req($method, $path, $body = null, $token = null, $files = null) {
    global $base, $allRaw;
    clearstatcache(true);
    $headers = [];
    if ($token) $headers[] = "Authorization: Bearer {$token}";
    $content = null;
    if ($files !== null) {
        $boundary = 'recette' . bin2hex(random_bytes(8));
        $headers[] = "Content-Type: multipart/form-data; boundary={$boundary}";
        $content = '';
        foreach ((array) $body as $key => $value) {
            $content .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$key}\"\r\n\r\n{$value}\r\n";
        }
        foreach ($files as $key => [$name, $data, $type]) {
            $content .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$key}\"; filename=\"{$name}\"\r\nContent-Type: {$type}\r\n\r\n{$data}\r\n";
        }
        $content .= "--{$boundary}--\r\n";
    } elseif ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        $content = json_encode($body, JSON_UNESCAPED_UNICODE);
    }
    $context = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $content, 'ignore_errors' => true, 'timeout' => 30]]);
    $raw = @file_get_contents($base . '/api' . $path, false, $context);
    $status = 0;
    $responseHeaders = [];
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+ (\d+)#', $line, $m)) $status = (int) $m[1];
        else $responseHeaders[strtolower(strtok($line, ':'))] = trim(substr($line, strpos($line, ':') + 1));
    }
    $allRaw .= "\n" . $raw;
    return ['status' => $status, 'raw' => (string) $raw, 'json' => json_decode((string) $raw, true), 'headers' => $responseHeaders];
}
function data($response) { return $response['json']['data'] ?? null; }
function status_is($label, $response, $expected) { check("{$label} : {$expected}", $response['status'] === $expected, "reçu {$response['status']} " . $response['raw']); }

$root = dirname(__DIR__);

section('Connexion');
status_is('mauvais mot de passe', req('POST', '/auth/login', ['email' => $email, 'password' => 'faux']), 401);
$login = req('POST', '/auth/login', ['email' => $email, 'password' => $password]);
status_is('connexion', $login, 200);
$token = data($login)['token'] ?? null;
check('jeton reçu', (bool) $token);
foreach (['/projects/all', '/forms', '/contact', '/partners/all', '/project-testimonials', '/admin/users', '/admin/dashboard/stats', '/attendance'] as $path) {
    status_is("GET {$path} sans jeton", req('GET', $path), 401);
}

section('Organisation');
$org = req('GET', '/organization');
status_is('lecture publique', $org, 200);
check('coordonnées de la migration', data($org)['phone'] === '+509 47 41 8737' && data($org)['address'] === '190, rue 15-16 B, Cap-Haïtien, Haïti', data($org));
check('trois fondateurs dans l\'ordre', array_column(data($org)['founders'], 'name') === ['Rodely JEAN', 'Fabrice SAINTILMA', 'Gueslander Lynx LAURENT'], data($org));
status_is('modification', req('PUT', '/organization', ['name' => 'DevDynamics', 'email' => 'contact@dev-dynamics.org', 'phone' => '+509 47 41 8737', 'address' => 'Adresse modifiée', 'mission' => 'M', 'description' => "Un.\n\nDeux."], $token), 200);
check('modification relue', data(req('GET', '/organization'))['address'] === 'Adresse modifiée');
status_is('téléphone trop long', req('PUT', '/organization', ['name' => 'D', 'email' => 'a@b.org', 'phone' => str_repeat('1', 21)], $token), 400);
status_is('ajout fondateur', req('POST', '/founders', ['name' => 'Test', 'role' => 'R', 'order_position' => 9], $token), 201);
$founders = data(req('GET', '/organization'))['founders'];
$testFounder = end($founders);
status_is('modif fondateur', req('PUT', "/founders/{$testFounder['id']}", ['name' => 'Test2', 'role' => 'R2', 'order_position' => 9], $token), 200);
status_is('suppr fondateur', req('DELETE', "/founders/{$testFounder['id']}", null, $token), 200);
check('fondateur retiré', count(data(req('GET', '/organization'))['founders']) === 3);

section('Projets');
$public = req('GET', '/projects');
status_is('liste publique', $public, 200);
check('7 réalisations, Essor en tête', count(data($public)) === 7 && data($public)[0]['slug'] === 'essor', data($public));
check('le statut ne sort pas', !array_key_exists('status', data($public)[0]));
status_is('fiche publique', req('GET', '/projects/zonpam'), 200);
status_is('fiche absente', req('GET', '/projects/absent'), 404);
$draft = ['name' => 'Été à l\'école', 'type' => 'formation', 'status' => 'draft', 'summary' => 'Résumé accentué', 'description' => 'D', 'participants' => '20', 'start_date' => '2026-01-01', 'end_date' => '2026-02-01', 'external_url' => 'https://exemple.org'];
$created = req('POST', '/projects', $draft, $token);
status_is('création', $created, 201);
check('adresse courte sans accent', data($created)['slug'] === 'ete-a-l-ecole', data($created));
$dup = req('POST', '/projects', $draft, $token);
status_is('même nom', $dup, 201);
check('seconde adresse distincte', data($dup)['slug'] === 'ete-a-l-ecole-2', data($dup));
status_is('brouillon invisible (fiche)', req('GET', '/projects/ete-a-l-ecole'), 404);
check('brouillon invisible (liste)', !in_array('ete-a-l-ecole', array_column(data(req('GET', '/projects')), 'slug'), true));
$all = data(req('GET', '/projects/all', null, $token));
$byslug = array_column($all, null, 'slug');
$pid = (int) $byslug['ete-a-l-ecole']['id'];
$pid2 = (int) $byslug['ete-a-l-ecole-2']['id'];
check('accents enregistrés', $byslug['ete-a-l-ecole']['name'] === 'Été à l\'école', $byslug['ete-a-l-ecole']);
status_is('lien javascript refusé', req('POST', '/projects', ['external_url' => 'javascript:alert(1)'] + $draft, $token), 400);
status_is('publication', req('PUT', "/projects/{$pid}", ['status' => 'published', 'name' => 'Nom changé'] + $draft, $token), 200);
$fiche = req('GET', '/projects/ete-a-l-ecole');
status_is('publié visible, adresse stable', $fiche, 200);
check('modification relue', data($fiche)['name'] === 'Nom changé' && (int) data($fiche)['participants'] === 20, data($fiche));
status_is('modifier un absent', req('PUT', '/projects/999999', $draft, $token), 404);
status_is('suppression du doublon', req('DELETE', "/projects/{$pid2}", null, $token), 200);

status_is('masquer', req('PUT', "/projects/{$pid}/status", ['status' => 'hidden'], $token), 200);
status_is('masqué : fiche absente', req('GET', '/projects/ete-a-l-ecole'), 404);
check('masqué : hors de la liste', !in_array('ete-a-l-ecole', array_column(data(req('GET', '/projects')), 'slug'), true));
check("masqué : présent dans l'admin", array_column(data(req('GET', '/projects/all', null, $token)), 'status', 'slug')['ete-a-l-ecole'] === 'hidden');
status_is('réafficher', req('PUT', "/projects/{$pid}/status", ['status' => 'published'], $token), 200);
status_is('réaffiché : fiche présente', req('GET', '/projects/ete-a-l-ecole'), 200);

section('Images');
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M/wHwAEBgIApD5fRAAAAABJRU5ErkJggg==');
status_is('envoi sans jeton', req('POST', '/uploads', [], null, ['file' => ['a.png', $png, 'image/png']]), 401);
$up = req('POST', '/uploads', [], $token, ['file' => ['a.png', $png, 'image/png']]);
status_is('envoi PNG', $up, 201);
$image = data($up)['path'] ?? '';
check('fichier sur le disque, nom aléatoire', preg_match('#^uploads/[a-f0-9]{32}\.png$#', $image) && is_file("{$root}/{$image}"), $up);
status_is('PHP déguisé refusé', req('POST', '/uploads', [], $token, ['file' => ['a.png', '<?php echo 1;', 'image/png']]), 400);
status_is('SVG refusé', req('POST', '/uploads', [], $token, ['file' => ['a.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>', 'image/svg+xml']]), 400);
status_is('image sur un projet', req('PUT', "/projects/{$pid}", ['status' => 'published', 'image_url' => $image] + $draft, $token), 200);
check('image relue', data(req('GET', '/projects/ete-a-l-ecole'))['image_url'] === $image);

section('Formulaires');
$fields = [
    ['type' => 'text', 'label' => 'Nom', 'required' => 1],
    ['type' => 'textarea', 'label' => 'Commentaire'],
    ['type' => 'number', 'label' => 'Âge', 'chart' => 'bar'],
    ['type' => 'date', 'label' => 'Date'],
    ['type' => 'single', 'label' => 'Un choix', 'options' => ['A', 'B'], 'chart' => 'pie'],
    ['type' => 'multiple', 'label' => 'Plusieurs', 'options' => ['X', 'Y', 'Z'], 'chart' => 'bar'],
    ['type' => 'select', 'label' => 'Liste', 'options' => ['L1', 'L2']],
    ['type' => 'scale', 'label' => 'Note', 'chart' => 'bar'],
    ['type' => 'yesno', 'label' => 'Recommandez-vous ?', 'chart' => 'pie'],
];
$meta = ['project_id' => $pid, 'title' => 'Enquête été', 'intro' => 'Intro', 'thanks_message' => 'Merci à vous', 'closes_at' => '', 'one_per_device' => 1];
status_is('sans question', req('POST', '/forms', $meta + ['fields' => []], $token), 400);
status_is('projet inexistant', req('POST', '/forms', ['project_id' => 999999] + $meta + ['fields' => $fields], $token), 400);
$form = req('POST', '/forms', $meta + ['fields' => $fields], $token);
status_is('création', $form, 201);
$fid = (int) (data($form)['id'] ?? 0);
$detail = data(req('GET', "/forms/{$fid}", null, $token));
check('9 questions dans l\'ordre', array_column($detail['fields'], 'label') === array_column($fields, 'label'), $detail['fields'] ?? null);
check('options relues en liste', $detail['fields'][4]['options'] === ['A', 'B'], $detail['fields'][4]);
$slug = $detail['slug'];
$ids = array_column($detail['fields'], 'id', 'label');
status_is('brouillon introuvable', req('GET', "/forms/public/{$slug}"), 404);
status_is('ouverture', req('PUT', "/forms/{$fid}/status", ['status' => 'open'], $token), 200);
$pub = req('GET', "/forms/public/{$slug}");
status_is('page publique', $pub, 200);
check('état ouvert et 9 questions', data($pub)['state'] === 'open' && count(data($pub)['fields']) === 9, data($pub));
check('pas de slug ni d\'id de formulaire exposés en trop', !isset(data($pub)['id']));

$answer = function ($name, $choice, $age, $scale, $yes) use ($ids) {
    return [$ids['Nom'] => $name, $ids['Commentaire'] => 'Très bien', $ids['Âge'] => $age, $ids['Date'] => '2026-11-04', $ids['Un choix'] => $choice,
            $ids['Plusieurs'] => ['X', 'Z'], $ids['Liste'] => 'L2', $ids['Note'] => $scale, $ids['Recommandez-vous ?'] => $yes];
};
$token1 = str_repeat('a', 32);
$send = fn($answers, $device) => req('POST', "/forms/public/{$slug}/responses", ['answers' => $answers, 'device_token' => $device]);
status_is('obligatoire vide', $send([$ids['Commentaire'] => 'x'], $token1), 400);
status_is('sans appareil', req('POST', "/forms/public/{$slug}/responses", ['answers' => $answer('M', 'A', '20', '4', 'oui')]), 400);
$r = $send($answer('=Marié', 'A', '20', '4', 'oui'), $token1);
status_is('première réponse', $r, 201);
check('remerciement rendu', data($r)['thanks_message'] === 'Merci à vous', $r['raw']);
status_is('même appareil refusé', $send($answer('Autre', 'B', '30', '2', 'non'), $token1), 409);
status_is('autre appareil', $send($answer('Jean', 'B', '30', '2', 'non'), str_repeat('b', 32)), 201);
status_is('troisième', $send($answer('Ana', 'A', '40', '5', 'oui'), str_repeat('c', 32)), 201);

section('Règles après réponses');
$saved = data(req('GET', "/forms/{$fid}", null, $token));
$asInput = array_map(fn($f) => ['id' => $f['id'], 'type' => $f['type'], 'label' => $f['label'], 'options' => $f['options'], 'required' => $f['required'], 'hidden' => $f['hidden'], 'chart' => $f['chart']], $saved['fields']);
check('compteur de réponses', (int) $saved['response_count'] === 3, $saved['response_count']);
$without = array_slice($asInput, 1);
status_is('retirer une question', req('PUT', "/forms/{$fid}", $meta + ['fields' => $without], $token), 400);
$changed = $asInput; $changed[0]['type'] = 'number';
status_is('changer le type', req('PUT', "/forms/{$fid}", $meta + ['fields' => $changed], $token), 400);
$changed = $asInput; $changed[4]['options'] = ['A'];
status_is('retirer un choix', req('PUT', "/forms/{$fid}", $meta + ['fields' => $changed], $token), 400);
$changed = $asInput; $changed[4]['options'] = ['A', 'B', 'C']; $changed[1]['hidden'] = 1; $changed[0]['label'] = 'Votre nom'; $changed[] = ['type' => 'yesno', 'label' => 'Nouvelle'];
status_is('ajouter, masquer, renommer', req('PUT', "/forms/{$fid}", $meta + ['fields' => $changed], $token), 200);
$after = data(req('GET', "/forms/{$fid}", null, $token));
check('10 questions, libellé changé', count($after['fields']) === 10 && $after['fields'][0]['label'] === 'Votre nom', $after['fields']);
$publicNow = data(req('GET', "/forms/public/{$slug}"));
check('question masquée absente du public', !in_array('Commentaire', array_column($publicNow['fields'], 'label'), true) && count($publicNow['fields']) === 9, $publicNow);

// Comme le constructeur : on renvoie toujours les questions avec leur identifiant
$current = array_map(fn($f) => ['id' => $f['id'], 'type' => $f['type'], 'label' => $f['label'], 'options' => $f['options'], 'required' => $f['required'], 'hidden' => $f['hidden'], 'chart' => $f['chart']], $after['fields']);

section('Réponses, graphiques, exports');
$res = data(req('GET', "/forms/{$fid}/responses", null, $token));
check('3 lignes, 10 colonnes', count($res['rows']) === 3 && count($res['columns']) === 10, $res);
check('réponse masquée toujours lisible', in_array('Très bien', $res['rows'][0]['cells'], true), $res['rows'][0]);
$stats = array_column($res['stats'], null, 'label');
check('choix : A = 2, B = 1, C = 0', array_column($stats['Un choix']['series'], 'count', 'label') === ['A' => 2, 'B' => 1, 'C' => 0], $stats['Un choix']);
check('multiple : X = 3, Y = 0, Z = 3', array_column($stats['Plusieurs']['series'], 'count', 'label') === ['X' => 3, 'Y' => 0, 'Z' => 3], $stats['Plusieurs']);
check('échelle : moyenne 3,67', $stats['Note']['average'] === 3.67, $stats['Note']);
check('nombre : 20 à 40, moyenne 30', $stats['Âge']['min'] == 20 && $stats['Âge']['max'] == 40 && $stats['Âge']['average'] == 30, $stats['Âge']);
check('oui/non lisible', array_column($stats['Recommandez-vous ?']['series'], 'count', 'label') === ['Oui' => 2, 'Non' => 1], $stats['Recommandez-vous ?']);

$csv = req('GET', "/forms/{$fid}/export?format=csv", null, $token);
status_is('CSV', $csv, 200);
check('CSV type, BOM, accents, formule neutralisée', str_contains($csv['headers']['content-type'] ?? '', 'text/csv') && str_starts_with($csv['raw'], "\xEF\xBB\xBF") && str_contains($csv['raw'], 'Âge') && str_contains($csv['raw'], "'=Marié"), $csv['raw']);
check('CSV : nom de fichier', str_contains($csv['headers']['content-disposition'] ?? '', 'attachment') && str_contains($csv['headers']['content-disposition'] ?? '', '.csv'), $csv['headers']);
$xls = req('GET', "/forms/{$fid}/export?format=excel", null, $token);
status_is('Excel', $xls, 200);
check('Excel : XML valide', @simplexml_load_string($xls['raw']) !== false, substr($xls['raw'], 0, 200));
$pdf = req('GET', "/forms/{$fid}/export?format=pdf", null, $token);
status_is('PDF', $pdf, 200);
check('PDF : document et logo', str_starts_with($pdf['raw'], '%PDF-') && str_contains($pdf['raw'], '/DCTDecode') && ($pdf['headers']['content-type'] ?? '') === 'application/pdf', substr($pdf['raw'], 0, 50));
file_put_contents(sys_get_temp_dir() . '/recette-formulaire.pdf', $pdf['raw']);
status_is('format inconnu', req('GET', "/forms/{$fid}/export?format=doc", null, $token), 400);
status_is('export sans jeton', req('GET', "/forms/{$fid}/export?format=csv"), 401);

section('Suspension et fermeture');
status_is('suspendre', req('PUT', "/forms/{$fid}/status", ['status' => 'suspended'], $token), 200);
$sus = data(req('GET', "/forms/public/{$slug}"));
check('page suspendue, sans questions', $sus['state'] === 'suspended' && !isset($sus['fields']), $sus);
status_is('envoi refusé', $send($answer('X', 'A', '1', '1', 'oui'), str_repeat('d', 32)), 403);
status_is('rouvrir', req('PUT', "/forms/{$fid}/status", ['status' => 'open'], $token), 200);
status_is('date passée', req('PUT', "/forms/{$fid}", ['closes_at' => '2020-01-01T10:00'] + $meta + ['fields' => $current], $token), 200);
check('page fermée', data(req('GET', "/forms/public/{$slug}"))['state'] === 'closed');
status_is('envoi refusé après la date', $send($answer('X', 'A', '1', '1', 'oui'), str_repeat('d', 32)), 403);
status_is('date future', req('PUT', "/forms/{$fid}", ['closes_at' => '2099-01-01T10:00'] + $meta + ['fields' => $current], $token), 200);
check('page rouverte', data(req('GET', "/forms/public/{$slug}"))['state'] === 'open');
$noDevice = ['one_per_device' => 0] + $meta;
status_is('contrôle désactivé', req('PUT', "/forms/{$fid}", $noDevice + ['fields' => $current], $token), 200);
$a = $answer('Partagé', 'A', '5', '1', 'oui'); unset($a[$ids['Commentaire']]);
status_is('téléphone partagé : 1', req('POST', "/forms/public/{$slug}/responses", ['answers' => $a]), 201);
status_is('téléphone partagé : 2', req('POST', "/forms/public/{$slug}/responses", ['answers' => $a]), 201);
$rows = data(req('GET', "/forms/{$fid}/responses", null, $token))['rows'];
check('5 réponses', count($rows) === 5, count($rows));
status_is('supprimer une réponse', req('DELETE', "/forms/responses/{$rows[0]['id']}", null, $token), 200);
check('reste 4 réponses, liste admin à jour', (int) (array_column(data(req('GET', '/forms', null, $token)), 'response_count', 'id')[$fid] ?? 0) === 4);

section('Protection des projets');
status_is('projet avec formulaire protégé', req('DELETE', "/projects/{$pid}", null, $token), 409);

section('Témoignages');
$mp4 = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom" . str_repeat("\x00", 256);
$depot = ['name' => 'Marie', 'role_title' => 'Étudiante', 'content' => 'Très utile <b>vraiment</b>', 'consent' => 1];
status_is('collecte fermée', req('POST', '/project-testimonials/collect/ete-a-l-ecole', $depot), 403);
check('état fermé', (int) data(req('GET', '/project-testimonials/collect/ete-a-l-ecole'))['open'] === 0);
status_is('ouvrir la collecte', req('PUT', "/projects/{$pid}/testimonials", ['open' => true], $token), 200);
status_is('sans accord', req('POST', '/project-testimonials/collect/ete-a-l-ecole', ['consent' => 0] + $depot), 400);
status_is('lien non YouTube', req('POST', '/project-testimonials/collect/ete-a-l-ecole', ['video_url' => 'https://evil.org/x'] + $depot), 400);
status_is('dépôt simple', req('POST', '/project-testimonials/collect/ete-a-l-ecole', ['video_url' => 'https://youtu.be/dQw4w9WgXcQ'] + $depot), 201);
status_is('dépôt avec vidéo', req('POST', '/project-testimonials/collect/ete-a-l-ecole', ['name' => 'Jean', 'content' => 'Avec vidéo', 'consent' => '1'], null, ['video' => ['ma video.mp4', $mp4, 'video/mp4']]), 201);
status_is('faux fichier vidéo', req('POST', '/project-testimonials/collect/ete-a-l-ecole', ['name' => 'Faux', 'content' => 'x', 'consent' => '1'], null, ['video' => ['a.mp4', '<?php echo 1;', 'video/mp4']]), 400);
$list = data(req('GET', '/project-testimonials', null, $token));
check('2 dépôts en attente', count($list) === 2 && array_unique(array_column($list, 'status')) === ['pending'], $list);
$byName = array_column($list, null, 'name');
$video = $byName['Jean'];
$file = $video['video_file'];
check('nom aléatoire, dossier fermé', preg_match('/^[a-f0-9]{32}\.mp4$/', $file) && is_file("{$root}/uploads/videos-attente/{$file}") && !is_file("{$root}/uploads/videos/{$file}"), $video);
check('rien de public avant validation', data(req('GET', '/project-testimonials/project/ete-a-l-ecole')) === []);
$read = req('GET', "/project-testimonials/{$video['id']}/video", null, $token);
status_is('admin lit la vidéo', $read, 200);
check('type vidéo, contenu intact', ($read['headers']['content-type'] ?? '') === 'video/mp4' && $read['raw'] === $mp4, $read['headers']);
status_is('vidéo sans jeton', req('GET', "/project-testimonials/{$video['id']}/video"), 401);
status_is('publier', req('PUT', "/project-testimonials/{$video['id']}", ['status' => 'approved', 'featured' => true], $token), 200);
check('la vidéo devient publique', is_file("{$root}/uploads/videos/{$file}") && !is_file("{$root}/uploads/videos-attente/{$file}"));
$pubT = data(req('GET', '/project-testimonials/project/ete-a-l-ecole'));
check('visible sur la fiche', count($pubT) === 1 && $pubT[0]['video_file'] === $file, $pubT);
check("visible sur l'accueil", count(data(req('GET', '/project-testimonials/featured'))) === 1);
status_is('admin lit encore après publication', req('GET', "/project-testimonials/{$video['id']}/video", null, $token), 200);
status_is('refuser', req('PUT', "/project-testimonials/{$video['id']}", ['status' => 'rejected', 'featured' => true], $token), 200);
check('la vidéo redevient privée', !is_file("{$root}/uploads/videos/{$file}") && is_file("{$root}/uploads/videos-attente/{$file}"));
check("retiré du public et de l'accueil", data(req('GET', '/project-testimonials/project/ete-a-l-ecole')) === [] && data(req('GET', '/project-testimonials/featured')) === []);
$replaced = req('POST', "/project-testimonials/{$video['id']}/video", [], $token, ['video' => ['b.mp4', $mp4, 'video/mp4']]);
status_is('admin remplace', $replaced, 201);
check("l'ancien fichier disparaît", !is_file("{$root}/uploads/videos-attente/{$file}"));
$other = $byName['Marie'];
status_is('admin ajoute une vidéo', req('POST', "/project-testimonials/{$other['id']}/video", [], $token, ['video' => ['c.mp4', $mp4, 'video/mp4']]), 201);
status_is('retirer la vidéo', req('DELETE', "/project-testimonials/{$other['id']}/video", null, $token), 200);
check('colonne vidée', array_column(data(req('GET', '/project-testimonials', null, $token)), 'video_file', 'name')['Marie'] === null);
status_is('projet avec témoignage protégé (après formulaire)', req('DELETE', "/forms/{$fid}", null, $token), 200);
status_is('témoignages encore là : projet protégé', req('DELETE', "/projects/{$pid}", null, $token), 409);
$again = data(req('GET', '/project-testimonials', null, $token));
$left = array_column($again, 'video_file', 'id')[$video['id']];
foreach ($again as $item) {
    status_is('suppression témoignage', req('DELETE', "/project-testimonials/{$item['id']}", null, $token), 200);
}
check('le fichier part avec le témoignage', !is_file("{$root}/uploads/videos-attente/{$left}"));
status_is('projet libre : supprimé', req('DELETE', "/projects/{$pid}", null, $token), 200);

section('Partenaires');
$partners = req('GET', '/partners');
status_is('lecture publique', $partners, 200);
check('Alliance Française, sans lien', data($partners)[0]['name'] === 'Alliance Française du Cap-Haïtien' && array_keys(data($partners)[0]) === ['name', 'logo_url'], data($partners));
status_is('ajout', req('POST', '/partners', ['name' => 'Second', 'logo_url' => $image, 'is_active' => 1], $token), 201);
status_is('doublon', req('POST', '/partners', ['name' => 'Second', 'is_active' => 1], $token), 409);
$allP = data(req('GET', '/partners/all', null, $token));
$second = array_column($allP, null, 'name')['Second'];
status_is('ordre', req('PUT', '/partners/order', ['ids' => [(int) $second['id'], (int) $allP[0]['id']]], $token), 200);
check('ordre relu', data(req('GET', '/partners'))[0]['name'] === 'Second');
status_is('masquer', req('PUT', "/partners/{$second['id']}", ['name' => 'Second', 'logo_url' => $image, 'is_active' => 0], $token), 200);
check('masqué du public', count(data(req('GET', '/partners'))) === 1);
status_is('logo externe refusé', req('PUT', "/partners/{$second['id']}", ['name' => 'Second', 'logo_url' => 'https://evil.org/a.png'], $token), 400);
status_is('suppression', req('DELETE', "/partners/{$second['id']}", null, $token), 200);

section('Feuille de présence');
$presence = ['last_name' => 'Pierre', 'first_name' => 'Anaïs', 'identifier' => '001-234-567-8', 'gender' => 'F', 'age' => 24];
status_is('inscription', req('POST', '/attendance', $presence), 201);
status_is('doublon', req('POST', '/attendance', ['identifier' => '0012345678'] + $presence), 409);
$att = req('GET', '/attendance', null, $token);
status_is('liste', $att, 200);
$attPdf = req('GET', '/attendance/export', null, $token);
check('PDF présence', str_starts_with($attPdf['raw'], '%PDF-') && str_contains($attPdf['raw'], 'contact@dev-dynamics.org'), substr($attPdf['raw'], 0, 50));
status_is('suppression', req('DELETE', '/attendance/' . data($att)[0]['id'], null, $token), 200);

section('Administration');
$stats = req('GET', '/admin/dashboard/stats', null, $token);
status_is('tableau de bord', $stats, 200);
foreach (['messages_new', 'testimonials_pending', 'forms_open', 'responses_week', 'projects_published', 'articles_submitted'] as $key) {
    check("compteur {$key} lu", is_int(data($stats)[$key] ?? null), data($stats));
}
status_is('utilisateurs', req('GET', '/admin/users', null, $token), 200);

section('Messages');
$message = ['name' => 'Visiteur', 'email' => 'visiteur@exemple.org', 'message' => "Bonjour,\nje vous écris."];
status_is('sans sujet ni téléphone', req('POST', '/contact', $message), 201);
status_is('complet', req('POST', '/contact', ['subject' => 'Sujet é', 'phone' => '+509 1'] + $message), 201);
status_is('e-mail invalide', req('POST', '/contact', ['email' => 'x'] + $message), 400);
$messages = data(req('GET', '/contact', null, $token));
check('2 messages, statut nouveau, sujet vide accepté', count($messages) === 2 && $messages[1]['status'] === 'new' && $messages[1]['subject'] === '', $messages);
check('corps lisible avec accents', str_contains($messages[0]['message'], 'écris'), $messages[0]);
check('compteur non lus', data(req('GET', '/admin/dashboard/stats', null, $token))['messages_new'] === 2);
status_is('marquer lu', req('PUT', "/contact/{$messages[0]['id']}/status", ['status' => 'read'], $token), 200);
check('compteur à jour', data(req('GET', '/admin/dashboard/stats', null, $token))['messages_new'] === 1);
status_is('statut inconnu', req('PUT', "/contact/{$messages[0]['id']}/status", ['status' => 'unread'], $token), 400);
status_is('suppression', req('DELETE', "/contact/{$messages[0]['id']}", null, $token), 200);
$limit = null;
for ($i = 0; $i < 12; $i++) {
    $limit = req('POST', '/contact', $message);
    if ($limit['status'] === 429) break;
}
status_is('limite anti-spam', $limit, 429);
check('limite atteinte vers le 10e envoi', $i <= 10, $i);

section('Blog : comptes');
// Acces direct a la base pour ce que l'API ne montre pas : le temps qui passe
// (programmation) et le jeton du lien envoye par e-mail (reinitialisation).
$env = [];
foreach (file("{$root}/api/.env", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    if ($line[0] !== '#' && str_contains($line, '=')) { [$k, $v] = explode('=', $line, 2); $env[trim($k)] = trim($v); }
}
$pdo = new PDO("mysql:host={$env['DB_HOST']};dbname={$env['DB_NAME']};charset=utf8mb4", $env['DB_USER'], $env['DB_PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
function sql($query, $params = []) { global $pdo; $s = $pdo->prepare($query); $s->execute($params); return $s; }

$editorAccount = ['name' => 'Rédactrice Test', 'email' => 'redaction@recette.test', 'password' => 'redaction-2026', 'role' => 'editor'];
status_is('mot de passe trop court', req('POST', '/auth/register', ['password' => 'court'] + $editorAccount, $token), 400);
status_is('création d\'un rédacteur', req('POST', '/auth/register', $editorAccount, $token), 201);
status_is('même adresse', req('POST', '/auth/register', $editorAccount, $token), 409);
$editorLogin = req('POST', '/auth/login', ['email' => $editorAccount['email'], 'password' => $editorAccount['password']]);
status_is('connexion du rédacteur', $editorLogin, 200);
$etoken = data($editorLogin)['token'] ?? null;
check('rôle editor renvoyé', (data($editorLogin)['user']['role'] ?? null) === 'editor');
$editorId = (int) data($editorLogin)['user']['id'];

foreach (['/projects/all', '/forms', '/contact', '/partners/all', '/project-testimonials', '/admin/users', '/admin/dashboard/stats', '/attendance'] as $path) {
    status_is("rédacteur refusé sur GET {$path}", req('GET', $path, null, $etoken), 403);
}
status_is('rédacteur refusé : création de projet', req('POST', '/projects', $draft, $etoken), 403);
status_is('rédacteur refusé : création de compte', req('POST', '/auth/register', $editorAccount, $etoken), 403);
status_is('rédacteur : envoi d\'image permis', req('POST', '/uploads', null, $etoken, ['file' => ['a.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='), 'image/png']]), 201);

section('Blog : parcours d\'un article');
$article = ['title' => 'Créer son premier site : HTML', 'type' => 'tutoriel', 'summary' => 'Un premier pas.', 'content' => "## Début\n\n<script>alert(1)</script>\n\n[piège](javascript:alert(1))\n\n```html\n<p>Bonjour</p>\n```"];
status_is('brouillon sans titre', req('POST', '/blog/articles', ['title' => ''] + $article, $etoken), 400);
status_is('couverture externe refusée', req('POST', '/blog/articles', ['cover_url' => 'https://evil.org/a.png'] + $article, $etoken), 400);
$created = req('POST', '/blog/articles', ['summary' => ''] + $article, $etoken);
status_is('brouillon du rédacteur', $created, 201);
$aid = (int) data($created)['id'];
status_is('soumission sans résumé refusée', req('POST', "/blog/articles/{$aid}/submit", null, $etoken), 400);
// Le formulaire envoie toujours le projet : chaque envoi qui suit le garde
$article['project_id'] = (int) array_column(data(req('GET', '/projects')), null, 'slug')['zonpam']['id'];
status_is('le rédacteur complète', req('PUT', "/blog/articles/{$aid}", $article, $etoken), 200);
status_is('le rédacteur ne publie pas', req('PUT', "/blog/articles/{$aid}/status", ['status' => 'published'], $etoken), 403);
status_is('soumission', req('POST', "/blog/articles/{$aid}/submit", null, $etoken), 200);
status_is('soumis : plus modifiable par le rédacteur', req('PUT', "/blog/articles/{$aid}", $article, $etoken), 403);
status_is('soumis : plus supprimable par le rédacteur', req('DELETE', "/blog/articles/{$aid}", null, $etoken), 403);
check('compteur « à valider »', data(req('GET', '/admin/dashboard/stats', null, $token))['articles_submitted'] === 1);
check('invisible du public', data(req('GET', '/blog/posts')) === []);
status_is('renvoi sans remarque', req('PUT', "/blog/articles/{$aid}/status", ['status' => 'returned', 'note' => ' '], $token), 400);
status_is('renvoi', req('PUT', "/blog/articles/{$aid}/status", ['status' => 'returned', 'note' => 'Ajoute une conclusion.'], $token), 200);
$seen = data(req('GET', "/blog/articles/{$aid}", null, $etoken));
check('le rédacteur lit la remarque', $seen['state'] === 'returned' && $seen['review_note'] === 'Ajoute une conclusion.' && $seen['can_edit'] === true, $seen);
status_is('il corrige', req('PUT', "/blog/articles/{$aid}", ['content' => $article['content'] . "\n\nConclusion."] + $article, $etoken), 200);
status_is('il soumet à nouveau', req('POST', "/blog/articles/{$aid}/submit", null, $etoken), 200);
check('la remarque disparaît à la nouvelle soumission', data(req('GET', "/blog/articles/{$aid}", null, $etoken))['review_note'] === null);

// Un second redacteur ne voit pas l'article du premier
status_is('second rédacteur', req('POST', '/auth/register', ['email' => 'autre@recette.test'] + $editorAccount, $token), 201);
$otoken = data(req('POST', '/auth/login', ['email' => 'autre@recette.test', 'password' => $editorAccount['password']]))['token'];
check('il ne voit pas les articles des autres', data(req('GET', '/blog/articles', null, $otoken)) === []);
status_is('ni par leur numéro', req('GET', "/blog/articles/{$aid}", null, $otoken), 404);
status_is('ni pour les modifier', req('PUT', "/blog/articles/{$aid}", $article, $otoken), 404);
check('l\'admin voit tout', count(data(req('GET', '/blog/articles', null, $token))) === 1);

section('Blog : programmation');
status_is('date invalide', req('PUT', "/blog/articles/{$aid}/status", ['status' => 'published', 'publish_at' => '2026-02-30T10:00'], $token), 400);
$future = (new DateTime('+3 days', new DateTimeZone('America/Port-au-Prince')))->format('Y-m-d\TH:i');
$scheduled = req('PUT', "/blog/articles/{$aid}/status", ['status' => 'published', 'publish_at' => $future], $token);
status_is('programmation', $scheduled, 200);
check('adresse courte fixée', (data($scheduled)['slug'] ?? null) === 'creer-son-premier-site-html' && data($scheduled)['scheduled'] === true, $scheduled['raw']);
$admin = data(req('GET', "/blog/articles/{$aid}", null, $token));
check('état programmé, heure d\'Haïti relue', $admin['state'] === 'scheduled' && $admin['publish_at_local'] === $future, $admin);
check('avant l\'heure : absent de la liste', data(req('GET', '/blog/posts')) === []);
$page = @file_get_contents("{$base}/blog/creer-son-premier-site-html", false, stream_context_create(['http' => ['ignore_errors' => true]]));
check('avant l\'heure : article introuvable (404)', str_contains($http_response_header[0] ?? '', '404') && str_contains((string) $page, 'Article introuvable'), $http_response_header[0] ?? '');
check('avant l\'heure : absent du RSS et du plan du site', !str_contains(file_get_contents("{$base}/blog/rss.xml"), 'creer-son') && !str_contains(file_get_contents("{$base}/sitemap.xml"), 'creer-son'));

// Le temps passe : rien d'autre ne change en base que la date
sql("UPDATE blog_articles SET publish_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE id = ?", [$aid]);
$posts = data(req('GET', '/blog/posts'));
check('à l\'heure dite : dans la liste, sans intervention', count($posts) === 1 && $posts[0]['slug'] === 'creer-son-premier-site-html', $posts);
check('la liste ne donne ni contenu ni état', !array_key_exists('content', $posts[0]) && !array_key_exists('status', $posts[0]), $posts[0]);
check('visible sur la fiche du projet', count(data(req('GET', '/blog/posts?project=zonpam'))) === 1);
check('filtre par type', count(data(req('GET', '/blog/posts?type=actualite'))) === 0 && count(data(req('GET', '/blog/posts?type=tutoriel'))) === 1);
$page = file_get_contents("{$base}/blog/creer-son-premier-site-html");
check('page servie par le serveur, balises de partage', str_contains($page, '<meta property="og:title" content="Créer son premier site : HTML">') && str_contains($page, '<meta property="og:description" content="Un premier pas.">') && str_contains($page, 'og:image'), substr($page, 0, 600));
check('HTML de l\'article inoffensif', !str_contains($page, '<script>alert') && str_contains($page, '&lt;script&gt;'));
check('lien javascript sans href', !preg_match('/href="javascript/i', $page));
check('code affiché tel quel', str_contains($page, '<code class="language-html">&lt;p&gt;Bonjour&lt;/p&gt;'));
check('coloration chargée pour le code', str_contains($page, 'highlight.min.js'));
check('auteur et durée de lecture', str_contains($page, 'Rédactrice Test') && str_contains($page, 'min de lecture'));
$list = file_get_contents("{$base}/blog/");
check('liste du blog', str_contains($list, 'Créer son premier site') && str_contains($list, '<h1>DevDynamics Blog</h1>'));
check('RSS et plan du site', str_contains(file_get_contents("{$base}/blog/rss.xml"), '/blog/creer-son-premier-site-html') && str_contains(file_get_contents("{$base}/sitemap.xml"), '/blog/creer-son-premier-site-html'));
status_is('publié : plus modifiable par le rédacteur', req('PUT', "/blog/articles/{$aid}", $article, $etoken), 403);

status_is('l\'admin change le titre', req('PUT', "/blog/articles/{$aid}", ['title' => 'Nouveau titre'] + $article, $token), 200);
check('l\'adresse ne change pas', data(req('GET', '/blog/posts'))[0]['url'] === '/blog/creer-son-premier-site-html');
status_is('masquer', req('PUT', "/blog/articles/{$aid}/status", ['status' => 'hidden'], $token), 200);
check('masqué : absent', data(req('GET', '/blog/posts')) === []);
status_is('réafficher', req('PUT', "/blog/articles/{$aid}/status", ['status' => 'published'], $token), 200);
check('réaffiché, même adresse', (data(req('GET', '/blog/posts'))[0]['slug'] ?? null) === 'creer-son-premier-site-html');
status_is('renvoyer un article publié : impossible', req('PUT', "/blog/articles/{$aid}/status", ['status' => 'returned', 'note' => 'x'], $token), 409);

section('Blog : compte désactivé');
status_is('on ne se désactive pas soi-même', req('PUT', '/admin/users/' . data($login)['user']['id'] . '/active', ['active' => false], $token), 400);
status_is('désactivation', req('PUT', "/admin/users/{$editorId}/active", ['active' => false], $token), 200);
status_is('son jeton ne sert plus', req('GET', '/blog/articles', null, $etoken), 401);
status_is('il ne se connecte plus', req('POST', '/auth/login', ['email' => $editorAccount['email'], 'password' => $editorAccount['password']]), 403);
check('ses articles publiés restent en ligne', count(data(req('GET', '/blog/posts'))) === 1);
status_is('suppression du compte', req('DELETE', "/admin/users/{$editorId}", null, $token), 200);
$after = data(req('GET', '/blog/posts'));
check('article toujours en ligne, sous son nom', count($after) === 1 && $after[0]['author_name'] === 'Rédactrice Test', $after);

section('Mot de passe');
status_is('changer : mauvais mot de passe actuel', req('PUT', '/auth/password', ['current_password' => 'faux', 'new_password' => 'nouveau-mdp-2026'], $otoken), 400);
status_is('changer : trop court', req('PUT', '/auth/password', ['current_password' => $editorAccount['password'], 'new_password' => 'court'], $otoken), 400);
status_is('changer son mot de passe', req('PUT', '/auth/password', ['current_password' => $editorAccount['password'], 'new_password' => 'nouveau-mdp-2026'], $otoken), 200);
status_is('connexion avec le nouveau', req('POST', '/auth/login', ['email' => 'autre@recette.test', 'password' => 'nouveau-mdp-2026']), 200);

$unknown = req('POST', '/auth/forgot', ['email' => 'personne@recette.test']);
$known = req('POST', '/auth/forgot', ['email' => 'autre@recette.test']);
status_is('oubli : adresse inconnue', $unknown, 200);
check('même réponse, que le compte existe ou non', $unknown['json']['message'] === $known['json']['message']);
$reset = sql("SELECT r.id, r.expires_at FROM password_resets r JOIN users u ON u.id = r.user_id WHERE u.email = 'autre@recette.test'")->fetchAll();
check('un lien, valable une heure', count($reset) === 1 && abs(strtotime($reset[0]['expires_at'] . ' UTC') - time() - 3600) < 120, $reset);
// Le jeton n'est pas lisible en base (seule son empreinte y est) : on en pose un connu
$known = bin2hex(random_bytes(32));
sql("UPDATE password_resets SET token_hash = ? WHERE id = ?", [hash('sha256', $known), $reset[0]['id']]);
status_is('lien inconnu', req('POST', '/auth/reset', ['token' => str_repeat('a', 64), 'password' => 'encore-un-mdp-26']), 400);
status_is('réinitialisation', req('POST', '/auth/reset', ['token' => $known, 'password' => 'encore-un-mdp-26']), 200);
status_is('le lien ne sert qu\'une fois', req('POST', '/auth/reset', ['token' => $known, 'password' => 'encore-un-mdp-27']), 400);
status_is('connexion après réinitialisation', req('POST', '/auth/login', ['email' => 'autre@recette.test', 'password' => 'encore-un-mdp-26']), 200);
req('POST', '/auth/forgot', ['email' => 'autre@recette.test']);
$expired = bin2hex(random_bytes(32));
sql("UPDATE password_resets SET token_hash = ?, expires_at = UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE user_id = (SELECT id FROM users WHERE email = 'autre@recette.test') AND used_at IS NULL", [hash('sha256', $expired)]);
status_is('lien expiré', req('POST', '/auth/reset', ['token' => $expired, 'password' => 'encore-un-mdp-28']), 400);

section('Blog : anciennes adresses et nettoyage');
status_is('suppression de l\'article par l\'admin', req('DELETE', "/blog/articles/{$aid}", null, $token), 200);
check('le blog vide le dit', str_contains(file_get_contents("{$base}/blog/"), 'Aucun article pour le moment'));

section('Newsletter : inscription');
// Les e-mails partent vers tests/smtp_sink.php, qui les ecrit dans $sinkDir
function mails() {
    global $sinkDir;
    clearstatcache(true);
    return array_map(function ($file) {
        $raw = file_get_contents($file);
        preg_match('/^X-Sink-To: (.*)$/m', $raw, $to);
        preg_match('/^Subject: (.*)$/m', $raw, $subject);
        $body = substr($raw, strpos($raw, "\r\n\r\n") + 4);
        // Ne decoder que ce que l'e-mail annonce : « t=25... » deviendrait « t%... »
        if (preg_match('/^Content-Transfer-Encoding: quoted-printable/mi', $raw)) $body = quoted_printable_decode($body);
        if (preg_match('/^Content-Transfer-Encoding: base64/mi', $raw)) $body = base64_decode($body);
        return ['to' => trim($to[1] ?? ''), 'subject' => iconv_mime_decode(trim($subject[1] ?? ''), 0, 'UTF-8'), 'raw' => $raw, 'body' => $body];
    }, glob("{$sinkDir}/*.eml"));
}
function clear_mails() { global $sinkDir; array_map('unlink', glob("{$sinkDir}/*.eml")); }
function page($method, $path, $form = null) {
    global $base;
    $context = stream_context_create(['http' => ['method' => $method, 'ignore_errors' => true, 'timeout' => 30,
        'header' => 'Content-Type: application/x-www-form-urlencoded', 'content' => $form === null ? null : (is_string($form) ? $form : http_build_query($form))]]);
    $body = @file_get_contents($base . $path, false, $context);
    preg_match('#^HTTP/\S+ (\d+)#', $http_response_header[0] ?? '', $m);
    return ['status' => (int) ($m[1] ?? 0), 'body' => (string) $body, 'raw' => (string) $body];
}
function choices_of($email) {
    return (string) sql("SELECT GROUP_CONCAT(c.category ORDER BY c.category) FROM newsletter_choices c JOIN newsletter_subscribers s ON s.id = c.subscriber_id WHERE s.email = ?", [$email])->fetchColumn();
}
function add_subscriber($email, $status, array $categories) {
    sql("INSERT INTO newsletter_subscribers (email, status, token, confirmed_at) VALUES (?, ?, ?, UTC_TIMESTAMP())", [$email, $status, bin2hex(random_bytes(32))]);
    foreach ($categories as $category) sql("INSERT INTO newsletter_choices SELECT id, ? FROM newsletter_subscribers WHERE email = ?", [$category, $email]);
}
function token_in($text) { preg_match('/[?&]t=([a-f0-9]{64})/', $text, $m); return $m[1] ?? null; }

check('serveur SMTP d\'essai indiqué', $sinkDir && is_dir($sinkDir), 'dossier en 5e argument');
clear_mails();
$blogPage = file_get_contents("{$base}/blog/");
check('formulaire sur la page du blog', str_contains($blogPage, 'action="/blog/newsletter.php"') && str_contains($blogPage, 'name="categories[]" value="tutoriel"'));

status_is('adresse invalide', page('POST', '/blog/newsletter.php', ['action' => 'subscribe', 'email' => 'x', 'categories' => ['actualite']]), 400);
status_is('aucun type coché', page('POST', '/blog/newsletter.php', ['action' => 'subscribe', 'email' => 'lea@recette.test']), 400);
status_is('robot (champ piège) : même réponse', page('POST', '/blog/newsletter.php', ['action' => 'subscribe', 'email' => 'robot@recette.test', 'categories' => ['tutoriel'], 'website' => 'x']), 200);
check('robot : rien en base ni envoyé', !sql("SELECT id FROM newsletter_subscribers WHERE email = 'robot@recette.test'")->fetch() && mails() === []);

$sub = page('POST', '/blog/newsletter.php', ['action' => 'subscribe', 'email' => ' Lea@Recette.TEST ', 'categories' => ['tutoriel']]);
status_is('inscription', $sub, 200);
check('page « vérifiez votre boîte »', str_contains($sub['body'], 'Vérifiez votre boîte e-mail'));
$row = sql("SELECT * FROM newsletter_subscribers WHERE email = 'lea@recette.test'")->fetch(PDO::FETCH_ASSOC);
check('en attente, tutoriels seulement', $row && $row['status'] === 'pending' && choices_of('lea@recette.test') === 'tutoriel', $row);
$sent = mails();
check('e-mail de confirmation envoyé', count($sent) === 1 && $sent[0]['to'] === 'lea@recette.test' && str_contains($sent[0]['subject'], 'Confirmez'), $sent);
$leaToken = token_in($sent[0]['body'] ?? '');
check('lien de confirmation valable', $leaToken === $row['token'], $sent[0]['body'] ?? '');

page('POST', '/blog/newsletter.php', ['action' => 'subscribe', 'email' => 'lea@recette.test', 'categories' => ['tutoriel']]);
check('seconde demande rapprochée : pas de second e-mail', count(mails()) === 1);

$view = page('GET', "/blog/newsletter.php?action=confirm&t={$leaToken}");
check('ouvrir le lien n\'active rien (antivirus des messageries)', $view['status'] === 200 && str_contains($view['body'], 'Confirmer mon abonnement')
    && sql("SELECT status FROM newsletter_subscribers WHERE email = 'lea@recette.test'")->fetchColumn() === 'pending');
status_is('confirmation', page('POST', '/blog/newsletter.php', ['action' => 'confirm', 't' => $leaToken]), 200);
check('abonnement actif', sql("SELECT status FROM newsletter_subscribers WHERE email = 'lea@recette.test'")->fetchColumn() === 'active');
status_is('lien inconnu', page('GET', '/blog/newsletter.php?action=confirm&t=' . str_repeat('0', 64)), 404);

// Confirmation trop tardive
page('POST', '/blog/newsletter.php', ['action' => 'subscribe', 'email' => 'tard@recette.test', 'categories' => ['actualite']]);
$tard = sql("SELECT token FROM newsletter_subscribers WHERE email = 'tard@recette.test'")->fetchColumn();
sql("UPDATE newsletter_subscribers SET confirm_expires_at = UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE email = 'tard@recette.test'");
status_is('lien de confirmation expiré', page('POST', '/blog/newsletter.php', ['action' => 'confirm', 't' => $tard]), 410);

// Deja abonne : la meme reponse, et un e-mail pour gerer ses choix
sql("UPDATE newsletter_subscribers SET confirm_sent_at = UTC_TIMESTAMP() - INTERVAL 1 HOUR WHERE email = 'lea@recette.test'");
clear_mails();
$again = page('POST', '/blog/newsletter.php', ['action' => 'subscribe', 'email' => 'lea@recette.test', 'categories' => ['actualite']]);
check('déjà abonnée : même réponse', str_contains($again['body'], 'Vérifiez votre boîte e-mail'));
check('ses choix ne changent pas sans elle', choices_of('lea@recette.test') === 'tutoriel');
check('elle reçoit le lien pour gérer ses choix', count(mails()) === 1 && str_contains(mails()[0]['body'], 'déjà abonnée') && token_in(mails()[0]['body']) === $leaToken);

section('Newsletter : choix et désinscription');
$manage = page('GET', "/blog/newsletter.php?t={$leaToken}");
check('page de gestion', $manage['status'] === 200 && str_contains($manage['body'], 'Enregistrer mes choix'));
status_is('aucun choix', page('POST', '/blog/newsletter.php', ['action' => 'preferences', 't' => $leaToken]), 400);
status_is('ajouter les actualités', page('POST', '/blog/newsletter.php', ['action' => 'preferences', 't' => $leaToken, 'categories' => ['actualite', 'tutoriel']]), 200);
check('choix enregistrés', choices_of('lea@recette.test') === 'actualite,tutoriel');

page('POST', '/blog/newsletter.php', ['action' => 'subscribe', 'email' => 'partir@recette.test', 'categories' => ['tutoriel']]);
$partir = sql("SELECT token FROM newsletter_subscribers WHERE email = 'partir@recette.test'")->fetchColumn();
page('POST', '/blog/newsletter.php', ['action' => 'confirm', 't' => $partir]);
$view = page('GET', "/blog/newsletter.php?action=unsubscribe&t={$partir}");
check('ouvrir le lien de désinscription ne désabonne pas', str_contains($view['body'], 'Me désabonner') && sql("SELECT status FROM newsletter_subscribers WHERE token = ?", [$partir])->fetchColumn() === 'active');
$oneClick = page('POST', "/blog/newsletter.php?action=unsubscribe&t={$partir}", 'List-Unsubscribe=One-Click');
check('désinscription en un clic d\'une messagerie', $oneClick['status'] === 200 && $oneClick['body'] === '' && sql("SELECT status FROM newsletter_subscribers WHERE token = ?", [$partir])->fetchColumn() === 'unsubscribed');

section('Newsletter : envoi');
// Abonnes poses directement : le formulaire est limite a 5 demandes par heure
for ($i = 1; $i <= 22; $i++) {
    add_subscriber("tuto{$i}@recette.test", 'active', ['tutoriel']);
}
add_subscriber('actu@recette.test', 'active', ['actualite']);
add_subscriber('attente@recette.test', 'pending', ['actualite', 'tutoriel']);
add_subscriber('echec@recette.test', 'active', ['tutoriel']);
// Destinataires attendus : lea (les deux), tuto1..22, echec (refuse par le serveur) = 24
$expected = 24;

$overview = data(req('GET', '/newsletter', null, $token));
check('chiffres de l\'admin', array_column($overview['categories'], 'subscribers', 'slug')['tutoriel'] === $expected && $overview['counts']['active'] === 25 && $overview['counts']['pending'] >= 1, $overview['counts']);
check('le jeton des abonnés ne sort pas', !str_contains(json_encode($overview), $leaToken));
$limit = (int) $env['NEWSLETTER_DAILY_LIMIT'];
check('plafond lu dans api/.env', $overview['daily_limit'] === $limit && $limit < $expected, $overview);

$nl = req('POST', '/blog/articles', ['title' => 'Tutoriel pour les abonnés', 'type' => 'tutoriel', 'summary' => 'Résumé de l\'envoi.', 'content' => 'Texte.'], $token);
$nid = (int) data($nl)['id'];
status_is('article non publié : pas d\'envoi', req('POST', "/newsletter/articles/{$nid}/send", null, $token), 409);
req('PUT', "/blog/articles/{$nid}/status", ['status' => 'published'], $token);
status_is('rédacteur refusé', req('POST', "/newsletter/articles/{$nid}/send", null, $otoken), 403);
status_is('rédacteur refusé : liste des abonnés', req('GET', '/newsletter', null, $otoken), 403);

clear_mails();
$batch = data(req('POST', "/newsletter/articles/{$nid}/send", null, $token));
check('premier lot', $batch['status'] === 'running' && $batch['sent'] + $batch['failed'] === 15 && $batch['total'] === $expected, $batch);
$batch = data(req('POST', "/newsletter/articles/{$nid}/send", null, $token));
check('second lot arrêté au plafond', $batch['sent'] + $batch['failed'] === $limit && $batch['remaining_today'] === 0, $batch);
$stop = data(req('POST', "/newsletter/articles/{$nid}/send", null, $token));
check('plafond atteint : rien de plus', ($stop['limit_reached'] ?? false) === true && count(mails()) === $limit, ['stop' => $stop, 'mails' => count(mails())]);
check('le plafond n\'est jamais dépassé', (int) sql("SELECT COUNT(*) FROM newsletter_deliveries WHERE sent_at > UTC_TIMESTAMP() - INTERVAL 1 DAY")->fetchColumn() === $limit);

// Le lendemain : les envois d'hier sortent des 24 heures glissantes
sql("UPDATE newsletter_deliveries SET sent_at = sent_at - INTERVAL 25 HOUR");
for ($i = 0; $i < 5 && ($batch['status'] ?? '') !== 'done'; $i++) {
    $batch = data(req('POST', "/newsletter/articles/{$nid}/send", null, $token));
}
check('reprise jusqu\'au bout', $batch['status'] === 'done' && $batch['sent'] === $expected - 1 && $batch['failed'] === 1, $batch);
$sent = mails();
$recipients = array_column($sent, 'to');
check('chaque abonné une fois, sans doublon', count($recipients) === $expected - 1 && count(array_unique($recipients)) === count($recipients), $recipients);
check('ni les actualités seules, ni l\'attente, ni les désabonnés', !array_intersect($recipients, ['actu@recette.test', 'attente@recette.test', 'partir@recette.test', 'tard@recette.test']));
check('Léa, qui reçoit les deux types, est servie', in_array('lea@recette.test', $recipients, true));
$lea = array_values(array_filter($sent, fn($m) => $m['to'] === 'lea@recette.test'))[0];
check('objet : le titre de l\'article', $lea['subject'] === 'Tutoriel pour les abonnés', $lea['subject']);
check('expéditeur DevDynamics Blog', str_contains($lea['raw'], 'DevDynamics Blog'));
check('lien vers l\'article', str_contains($lea['body'], '/blog/tutoriel-pour-les-abonnes'));
check('en-têtes de désinscription en un clic', str_contains($lea['raw'], "List-Unsubscribe: <") && str_contains($lea['raw'], $leaToken) && str_contains($lea['raw'], 'List-Unsubscribe-Post: List-Unsubscribe=One-Click'));
check('un destinataire par message', !preg_match('/^(Cc|Bcc):/mi', $lea['raw']) && count(explode(',', $lea['to'])) === 1);

clear_mails();
$again = req('POST', "/newsletter/articles/{$nid}/send", null, $token);
check('un article ne part qu\'une fois', data($again)['status'] === 'done' && mails() === []);
$sends = data(req('GET', '/newsletter', null, $token))['sends'];
check('état de l\'envoi dans l\'admin', ($sends[0]['article_id'] ?? null) === $nid && $sends[0]['sent'] === $expected - 1 && $sends[0]['failed'] === 1, $sends);

section('Catégories');
status_is('liste lue par un rédacteur', req('GET', '/blog/categories', null, $otoken), 200);
status_is('ajout refusé à un rédacteur', req('POST', '/blog/categories', ['name' => 'Pirate'], $otoken), 403);
status_is('nom vide', req('POST', '/blog/categories', ['name' => ' '], $token), 400);
status_is('déjà prise, sans égard aux accents', req('POST', '/blog/categories', ['name' => 'actualite'], $token), 409);
$new = req('POST', '/blog/categories', ['name' => 'Événement <b>', 'plural' => 'Événements'], $token);
status_is('ajout', $new, 201);
$cid = (int) data($new)['id'];
check('adresse de la catégorie', data($new)['slug'] === 'evenement-b', $new['raw']);
check('qui recevait tout la reçoit aussi, en attente compris', choices_of('lea@recette.test') === 'actualite,evenement-b,tutoriel' && choices_of('attente@recette.test') === 'actualite,evenement-b,tutoriel');
check('qui avait choisi ne change pas', choices_of('tuto1@recette.test') === 'tutoriel' && choices_of('partir@recette.test') === 'tutoriel');
status_is('article dans une catégorie inconnue', req('POST', '/blog/articles', ['title' => 'X', 'type' => 'inconnue'], $token), 400);
$ev = (int) data(req('POST', '/blog/articles', ['title' => 'Journée portes ouvertes', 'type' => 'evenement-b', 'summary' => 'R', 'content' => 'C'], $token))['id'];
req('PUT', "/blog/articles/{$ev}/status", ['status' => 'published'], $token);
$list = page('GET', '/blog/?type=evenement-b')['body'];
check('filtre, carte et formulaire du blog', str_contains($list, 'Journée portes ouvertes') && str_contains($list, 'Événement &lt;b&gt;') && str_contains($list, 'value="evenement-b"') && !str_contains($list, 'Événement <b>'));
check('page de l\'article', str_contains(page('GET', '/blog/journee-portes-ouvertes')['body'], '/blog/?type=evenement-b">Événements</a>'));
clear_mails();
$batch = data(req('POST', "/newsletter/articles/{$ev}/send", null, $token));
check('envoi aux seuls abonnés de la catégorie', $batch['status'] === 'done' && array_column(mails(), 'to') === ['lea@recette.test'] && str_contains(mails()[0]['body'], '« Événements »'), $batch);
status_is('renommer', req('PUT', "/blog/categories/{$cid}", ['name' => 'Rencontre', 'plural' => 'Rencontres'], $token), 200);
check('l\'article suit, l\'adresse reste', str_contains(page('GET', '/blog/?type=evenement-b')['body'], '>Rencontre</span>'));
status_is('renommer avec un nom pris', req('PUT', "/blog/categories/{$cid}", ['name' => 'Tutoriel'], $token), 409);
status_is('garder son propre nom', req('PUT', "/blog/categories/{$cid}", ['name' => 'Rencontre'], $token), 200);
status_is('suppression refusée : un article s\'y trouve', req('DELETE', "/blog/categories/{$cid}", null, $token), 409);
req('DELETE', "/blog/articles/{$ev}", null, $token);
$twin = data(req('POST', '/blog/categories', ['name' => 'Événement b'], $token));
check('adresse déjà prise : numérotée', $twin['slug'] === 'evenement-b-2', $twin);
status_is('supprimer la jumelle', req('DELETE', "/blog/categories/{$twin['id']}", null, $token), 200);
status_is('suppression d\'une catégorie vide', req('DELETE', "/blog/categories/{$cid}", null, $token), 200);
check('elle quitte les choix des abonnés', choices_of('lea@recette.test') === 'actualite,tutoriel');
status_is('catégorie introuvable', req('DELETE', "/blog/categories/{$cid}", null, $token), 404);

$actuId = (int) sql("SELECT id FROM newsletter_subscribers WHERE email = 'actu@recette.test'")->fetchColumn();
status_is('retirer un abonné', req('DELETE', "/newsletter/subscribers/{$actuId}", null, $token), 200);
check('ses données sont effacées', !sql("SELECT id FROM newsletter_subscribers WHERE id = ?", [$actuId])->fetch());
req('DELETE', "/blog/articles/{$nid}", null, $token);
check('l\'historique d\'envoi part avec l\'article', (int) sql("SELECT COUNT(*) FROM newsletter_sends")->fetchColumn() === 0);

$limited = null;
for ($i = 0; $i < 6; $i++) {
    $limited = page('POST', '/blog/newsletter.php', ['action' => 'subscribe', 'email' => "flot{$i}@recette.test", 'categories' => ['tutoriel']]);
    if ($limited['status'] === 429) break;
}
check('limite d\'inscriptions par heure', $limited['status'] === 429, $limited['status']);

section('Audience');
foreach (['/', '/index.html', '/blog', '/pages/contact.html'] as $path) req('POST', '/audience', ['path' => $path]);
req('POST', '/audience', ['path' => '/pages/realisation.html', 'project' => 'zonpam']);
foreach (['/pages/invente.html', '/pages/realisation.html', '/blog/article-absent', '/pages/admin-dashboard.html', ['x']] as $path) {
    status_is('page inconnue : réponse sans erreur', req('POST', '/audience', ['path' => $path, 'project' => 'absent']), 200);
}
$audience = data(req('GET', '/admin/audience', null, $token));
$views = array_column($audience['pages'], 'views', 'path');
check('accueil compté deux fois, une seule ligne', ($views['/'] ?? 0) === 2, $audience);
check('projet et blog comptés', ($views['/pages/realisation.html?p=zonpam'] ?? 0) === 1 && ($views['/blog/'] ?? 0) === 1, $audience);
check('seules les pages réelles comptent', count($views) === 4 && $audience['week'] === 5 && $audience['month'] === 5, $audience);

section('Connexion : essais limités');
$last = null;
for ($i = 0; $i < 22; $i++) {
    $last = req('POST', '/auth/login', ['email' => $email, 'password' => 'faux']);
    if ($last['status'] === 429) break;
}
status_is('essais répétés bloqués', $last, 429);
status_is('même le bon mot de passe attend', req('POST', '/auth/login', ['email' => $email, 'password' => $password]), 429);

section('Fuites');
check("l'empreinte d'appareil n'apparaît dans aucune réponse", !str_contains($allRaw, 'device_hash') && !str_contains($allRaw, hash('sha256', 'x')) && !str_contains($allRaw, $token1));
check('aucun détail SQL exposé au public', !preg_match('/SQLSTATE/', implode("\n", [req('POST', '/contact', [])['raw'], req('GET', '/projects/%00')['raw']])));

echo "\n" . ($total - $failures) . " / {$total} contrôles réussis\n";
exit($failures ? 1 : 0);
