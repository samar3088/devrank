<?php

/**
 * Stands in front of the local MySQL and refuses the first connections with the
 * real "Too many connections" answer (error 1040), then passes the rest through.
 *
 *     php tests/Support/busy-mysql.php <port> <refusals> [every]
 *
 * With "every", each group of that many connections starts with the refusals again.
 */
[, $port, $refusals] = $argv;
$every = (int) ($argv[3] ?? 0);

$server = stream_socket_server("tcp://127.0.0.1:$port") ?: exit(1);
echo "ready\n";

$refusal = "\xff".pack('v', 1040).'#08004Too many connections';
$pairs = [];
$count = 0;

while (true) {
    $read = [$server];
    foreach ($pairs as [$client, $mysql]) {
        array_push($read, $client, $mysql);
    }
    $write = $except = null;
    stream_select($read, $write, $except, null);

    foreach ($read as $socket) {
        if ($socket === $server) {
            $client = stream_socket_accept($server);
            $turn = $every ? $count % $every : $count;
            $count++;
            if ($turn < $refusals) {
                fwrite($client, substr(pack('V', strlen($refusal)), 0, 3)."\0".$refusal);
                fclose($client);
            } else {
                $pairs[] = [$client, stream_socket_client('tcp://127.0.0.1:3306')];
            }
            continue;
        }

        foreach ($pairs as $i => [$client, $mysql]) {
            if ($socket !== $client && $socket !== $mysql) {
                continue;
            }
            $data = fread($socket, 65536);
            if ($data === '' || $data === false) {
                fclose($client);
                fclose($mysql);
                unset($pairs[$i]);
            } else {
                fwrite($socket === $client ? $mysql : $client, $data);
            }
            break;
        }
    }
}
