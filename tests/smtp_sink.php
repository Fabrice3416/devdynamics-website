<?php
/**
 * Serveur SMTP d'essai pour tests/recette.php — machine locale uniquement.
 *
 *     php tests/smtp_sink.php 2525 /chemin/vers/dossier
 *
 * Accepte tout, n'envoie rien : chaque message est ecrit dans le dossier
 * (destinataire, puis le message brut). Un destinataire dont l'adresse
 * contient « echec » est refuse, pour essayer un envoi qui echoue.
 * Dans api/.env : SMTP_HOST=127.0.0.1, SMTP_PORT=2525, SMTP_SECURE=none.
 */

[$script, $port, $dir] = $argv + [null, '2525', null];
if (!$dir || !is_dir($dir)) {
    fwrite(STDERR, "Usage : php tests/smtp_sink.php PORT DOSSIER\n");
    exit(2);
}

$server = stream_socket_server("tcp://127.0.0.1:{$port}", $errno, $errstr);
if (!$server) {
    fwrite(STDERR, "Ecoute impossible : {$errstr}\n");
    exit(1);
}

$count = count(glob("{$dir}/*.eml"));
while ($client = stream_socket_accept($server, -1)) {
    $write = fn($line) => fwrite($client, $line . "\r\n");
    $write('220 sink ESMTP');
    $recipients = [];

    while (($line = fgets($client)) !== false) {
        $command = strtoupper(substr(trim($line), 0, 4));
        if ($command === 'EHLO' || $command === 'HELO') {
            $write('250-sink');
            $write('250-AUTH PLAIN');
            $write('250 8BITMIME');
        } elseif ($command === 'AUTH') {
            // « AUTH PLAIN » seul : le client attend 334 avant d'envoyer ses identifiants
            if (count(preg_split('/\s+/', trim($line))) < 3) {
                $write('334 ');
                fgets($client);
            }
            $write('235 ok');
        } elseif ($command === 'MAIL') {
            $recipients = [];
            $write('250 ok');
        } elseif ($command === 'RCPT') {
            preg_match('/<([^>]*)>/', $line, $m);
            if (str_contains($m[1] ?? '', 'echec')) {
                $write('550 refuse');
            } else {
                $recipients[] = $m[1] ?? '';
                $write('250 ok');
            }
        } elseif ($command === 'DATA') {
            $write('354 go');
            $data = '';
            while (($row = fgets($client)) !== false && rtrim($row, "\r\n") !== '.') {
                $data .= $row;
            }
            $count++;
            file_put_contents(sprintf('%s/%05d.eml', $dir, $count), 'X-Sink-To: ' . implode(',', $recipients) . "\r\n" . $data);
            $write('250 ok');
        } elseif ($command === 'RSET' || $command === 'NOOP') {
            $recipients = [];
            $write('250 ok');
        } elseif ($command === 'QUIT') {
            $write('221 bye');
            break;
        } else {
            $write('250 ok');
        }
    }
    fclose($client);
}
