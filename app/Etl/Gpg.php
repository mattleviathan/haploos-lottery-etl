<?php

namespace App\Etl;

use Throwable;

class Gpg
{
    public function __construct(
        private string $binary,
        private ?string $home,
        private ?string $passphrase,
    ) {}

    /**
     * Decrypt a file and hand the plaintext to $consumer as a stream, so the
     * plaintext is never written to disk.
     *
     * GnuPG only reports a corrupt or tampered file once it reaches the end,
     * after the consumer has already read most of it. A GpgException thrown
     * here therefore means whatever the consumer did must be discarded.
     *
     * @template T
     *
     * @param  callable(resource): T  $consumer
     * @return T
     */
    public function decrypt(string $path, callable $consumer): mixed
    {
        $command = [$this->binary, '--batch', '--quiet', '--no-tty'];
        $stderrFile = tempnam(sys_get_temp_dir(), 'gpg');
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', $stderrFile, 'w'],
        ];

        if ($this->home) {
            array_push($command, '--homedir', $this->home);
        }

        if ($this->passphrase) {
            array_push($command, '--pinentry-mode', 'loopback', '--passphrase-fd', '3');
            $descriptors[3] = ['pipe', 'r'];
        }

        array_push($command, '--decrypt', '--', $path);

        $process = proc_open($command, $descriptors, $pipes);

        if (! is_resource($process)) {
            @unlink($stderrFile);

            throw new GpgException('Could not start gpg.');
        }

        try {
            if (isset($pipes[3])) {
                fwrite($pipes[3], $this->passphrase."\n");
                fclose($pipes[3]);
            }

            $result = $consumer($pipes[1]);

            // Drain anything the consumer left unread so gpg can exit cleanly.
            while (! feof($pipes[1]) && fread($pipes[1], 65536) !== false);
        } catch (Throwable $e) {
            fclose($pipes[1]);
            proc_terminate($process);
            proc_close($process);
            @unlink($stderrFile);

            throw $e;
        }

        fclose($pipes[1]);
        $exitCode = proc_close($process);
        $stderr = trim((string) file_get_contents($stderrFile));
        @unlink($stderrFile);

        if ($exitCode !== 0) {
            throw new GpgException("gpg exited with code {$exitCode}: {$stderr}");
        }

        return $result;
    }
}
