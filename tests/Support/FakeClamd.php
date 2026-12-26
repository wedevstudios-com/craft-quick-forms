<?php

namespace wedevstudios\quickforms\tests\Support;

/**
 * A stand-in for ClamAV's daemon, in a process of its own: it answers `INSTREAM` like clamd, reporting the EICAR
 * test file as a virus and anything else as clean, and `PING` with `PONG`.
 */
final class FakeClamd
{
    /** @var resource|null */
    private $process = null;

    public int $port = 0;

    public function start(): string
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->port = (int)substr((string)strrchr((string)stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        $script = <<<'PHP'
$server = stream_socket_server('tcp://127.0.0.1:' . $argv[1]);
while ($client = @stream_socket_accept($server, 60)) {
    $command = '';
    while (!str_ends_with($command, "\0") && ($byte = fread($client, 1)) !== '' && $byte !== false) {
        $command .= $byte;
    }
    if ($command === "zPING\0") {
        fwrite($client, "PONG\0");
    } else {
        $data = '';
        while (($head = fread($client, 4)) !== false && strlen($head) === 4) {
            $length = unpack('N', $head)[1];
            if ($length === 0) {
                break;
            }
            while ($length > 0 && ($chunk = fread($client, $length)) !== '' && $chunk !== false) {
                $data .= $chunk;
                $length -= strlen($chunk);
            }
        }
        fwrite($client, str_contains($data, 'EICAR-STANDARD-ANTIVIRUS-TEST-FILE') ? "stream: Eicar-Test-Signature FOUND\0" : "stream: OK\0");
    }
    fclose($client);
}
PHP;
        $this->process = proc_open([PHP_BINARY, '-r', $script, (string)$this->port], [], $pipes);
        for ($i = 0; $i < 100; $i++) {
            $probe = @stream_socket_client("tcp://127.0.0.1:{$this->port}", $code, $message, 0.1);
            if ($probe !== false) {
                fwrite($probe, "zPING\0");
                fread($probe, 8);
                fclose($probe);
                break;
            }
            usleep(20000);
        }

        return "tcp://127.0.0.1:{$this->port}";
    }

    public function stop(): void
    {
        if ($this->process !== null) {
            proc_terminate($this->process);
            proc_close($this->process);
            $this->process = null;
        }
    }
}
