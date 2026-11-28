<?php

namespace App\Domain\Attendance;

use RuntimeException;

/**
 * 2.22 · Lee las marcas de un ponchador ZKTeco por la red (protocolo estándar ZK, puerto 4370, UDP o TCP),
 * igual que lo hace el programa del reloj. Solo lee: no borra marcas ni cambia nada en el reloj.
 *
 * Devuelve cada marca como [código del reloj, 'AAAA-MM-DD HH:MM:SS'] (hora local del reloj).
 */
class ZktecoClock
{
    public const CMD_CONNECT = 1000;
    public const CMD_EXIT = 1001;
    public const CMD_AUTH = 1102;
    public const CMD_ACK_OK = 2000;
    public const CMD_ACK_UNAUTH = 2005;
    public const CMD_ATTLOG_RRQ = 13;
    public const CMD_GET_FREE_SIZES = 50;
    public const CMD_PREPARE_DATA = 1500;
    public const CMD_DATA = 1501;
    public const CMD_FREE_DATA = 1502;
    public const CMD_PREPARE_BUFFER = 1503;
    public const CMD_READ_BUFFER = 1504;

    private const USHRT_MAX = 65535;

    /** @var resource|null */
    private $sock = null;

    private bool $tcp = false;

    private int $session = 0;

    private int $reply = self::USHRT_MAX - 1;

    private int $response = 0;

    private string $data = '';

    private string $buffer = '';

    private int $timeout = 8;

    /**
     * @return list<array{0: string, 1: string}>
     */
    public function attendance(string $ip, int $port = 4370, string $protocol = 'udp', ?int $commKey = null): array
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            throw new RuntimeException('La IP del ponchador no es válida.');
        }
        $this->tcp = $protocol === 'tcp';
        $errno = 0;
        $errstr = '';
        $sock = @stream_socket_client(($this->tcp ? 'tcp' : 'udp')."://{$ip}:{$port}", $errno, $errstr, $this->timeout);
        if (! $sock) {
            throw new RuntimeException("No se pudo conectar con el ponchador {$ip}:{$port} ({$errstr}).");
        }
        $this->sock = $sock;
        stream_set_timeout($sock, $this->timeout);
        $this->session = 0;
        $this->reply = self::USHRT_MAX - 1;
        $this->buffer = '';
        try {
            $this->connect($commKey);
            $records = $this->readRecordCount();
            if ($records === 0) {
                return [];
            }
            $raw = $this->readWithBuffer(self::CMD_ATTLOG_RRQ);

            return self::parseAttendance($raw, $records);
        } finally {
            try {
                $this->command(self::CMD_EXIT);
            } catch (\Throwable) {
            }
            fclose($sock);
            $this->sock = null;
        }
    }

    private function connect(?int $commKey): void
    {
        $this->command(self::CMD_CONNECT);
        if ($this->response === self::CMD_ACK_UNAUTH) {
            $this->command(self::CMD_AUTH, self::commKey((int) $commKey, $this->session));
        }
        if ($this->response !== self::CMD_ACK_OK) {
            throw new RuntimeException($this->response === self::CMD_ACK_UNAUTH
                ? 'El ponchador pide clave de comunicación: escríbala en Asistencia → Configuración.'
                : 'El ponchador no aceptó la conexión (respuesta '.$this->response.').');
        }
    }

    private function readRecordCount(): int
    {
        $this->command(self::CMD_GET_FREE_SIZES, '', 1024);
        if (strlen($this->data) < 80) {
            throw new RuntimeException('El ponchador no informó cuántas marcas tiene.');
        }
        $fields = array_values(unpack('l20', substr($this->data, 0, 80)));

        return max(0, (int) $fields[8]);
    }

    /** Lectura por bloques (como el programa del reloj). */
    private function readWithBuffer(int $command): string
    {
        $chunkMax = $this->tcp ? 0xFFC0 : 16 * 1024;
        $this->command(self::CMD_PREPARE_BUFFER, pack('CvVV', 1, $command, 0, 0), 1024);
        if ($this->response === self::CMD_DATA) {
            return $this->data;
        }
        if ($this->response !== self::CMD_ACK_OK && $this->response !== self::CMD_PREPARE_DATA) {
            throw new RuntimeException('El ponchador no preparó las marcas (respuesta '.$this->response.').');
        }
        $size = unpack('V', substr($this->data, 1, 4))[1];
        $out = '';
        for ($start = 0; $start < $size; $start += $chunkMax) {
            $out .= $this->readChunk($start, min($chunkMax, $size - $start));
        }
        $this->command(self::CMD_FREE_DATA);

        return $out;
    }

    private function readChunk(int $start, int $size): string
    {
        for ($try = 0; $try < 3; $try++) {
            $this->command(self::CMD_READ_BUFFER, pack('VV', $start, $size), $size + 32);
            if ($this->response === self::CMD_DATA) {
                $data = $this->data;
                $this->drainAck();

                return $data;
            }
            if ($this->response === self::CMD_PREPARE_DATA) {
                $out = '';
                while (true) {
                    [$resp, , , , $payload] = $this->receive();
                    if ($resp === self::CMD_DATA) {
                        $out .= $payload;
                    } else {
                        break;   // CMD_ACK_OK cierra el bloque
                    }
                }

                return $out;
            }
        }
        throw new RuntimeException('No se pudo leer el bloque de marcas del ponchador.');
    }

    /** En TCP, después de un bloque de datos el reloj suele mandar un ACK suelto: se descarta para no confundir la próxima respuesta. */
    private function drainAck(): void
    {
        if (! $this->tcp) {
            return;
        }
        stream_set_timeout($this->sock, 0, 300000);
        try {
            $this->receive();
        } catch (\Throwable) {
        } finally {
            stream_set_timeout($this->sock, $this->timeout);
        }
    }

    private function command(int $command, string $payload = '', int $responseSize = 1024): void
    {
        $packet = self::header($command, $payload, $this->session, $this->reply);
        $this->reply = ($this->reply + 1) % self::USHRT_MAX;
        if ($this->tcp) {
            $packet = pack('vvV', 0x5050, 0x7D82, strlen($packet)).$packet;
        }
        if (@fwrite($this->sock, $packet) === false) {
            throw new RuntimeException('No se pudo enviar al ponchador.');
        }
        if ($command === self::CMD_EXIT) {
            return;
        }
        [$resp, , $session, $reply, $data] = $this->receive($responseSize);
        $this->response = $resp;
        $this->data = $data;
        $this->reply = $reply;
        if ($command === self::CMD_CONNECT) {
            $this->session = $session;
        }
    }

    /** @return array{0: int, 1: int, 2: int, 3: int, 4: string} */
    private function receive(int $size = 1024): array
    {
        if ($this->tcp) {
            $top = $this->readBytes(8);
            $h = unpack('vm1/vm2/Vlen', $top);
            if ($h['m1'] !== 0x5050 || $h['m2'] !== 0x7D82) {
                throw new RuntimeException('Respuesta TCP no reconocida del ponchador.');
            }
            $packet = $this->readBytes($h['len']);
        } else {
            $read = [$this->sock];
            $none = null;
            if (! @stream_select($read, $none, $none, $this->timeout)) {
                throw new RuntimeException('El ponchador no respondió (revise la IP, el puerto y que esté encendido en la red).');
            }
            $packet = stream_socket_recvfrom($this->sock, max(2048, $size + 64));
            if ($packet === false || $packet === '') {
                throw new RuntimeException('El ponchador no respondió (revise la IP, el puerto y que esté encendido en la red).');
            }
        }
        if (strlen($packet) < 8) {
            throw new RuntimeException('Respuesta incompleta del ponchador.');
        }
        $h = unpack('vcmd/vsum/vsession/vreply', substr($packet, 0, 8));

        return [$h['cmd'], $h['sum'], $h['session'], $h['reply'], (string) substr($packet, 8)];
    }

    private function readBytes(int $n): string
    {
        while (strlen($this->buffer) < $n) {
            $chunk = fread($this->sock, max(8192, $n - strlen($this->buffer)));
            if ($chunk === false || $chunk === '') {
                if (stream_get_meta_data($this->sock)['timed_out'] ?? false) {
                    throw new RuntimeException('El ponchador no respondió a tiempo.');
                }
                throw new RuntimeException('El ponchador cerró la conexión.');
            }
            $this->buffer .= $chunk;
        }
        $out = substr($this->buffer, 0, $n);
        $this->buffer = (string) substr($this->buffer, $n);

        return $out;
    }

    /* -------------------------------------------------- funciones puras (con prueba) */

    public static function header(int $command, string $payload, int $session, int $reply): string
    {
        $raw = pack('vvvv', $command, 0, $session, $reply).$payload;
        $sum = self::checksum($raw);
        $next = ($reply + 1) % self::USHRT_MAX;

        return pack('vvvv', $command, $sum, $session, $next).$payload;
    }

    public static function checksum(string $bytes): int
    {
        $sum = 0;
        $len = strlen($bytes);
        for ($i = 0; $i + 1 < $len; $i += 2) {
            $sum += ord($bytes[$i]) | (ord($bytes[$i + 1]) << 8);
            if ($sum > self::USHRT_MAX) {
                $sum -= self::USHRT_MAX;
            }
        }
        if ($len % 2) {
            $sum += ord($bytes[$len - 1]);
        }
        while ($sum > self::USHRT_MAX) {
            $sum -= self::USHRT_MAX;
        }
        $sum = ~$sum;
        while ($sum < 0) {
            $sum += self::USHRT_MAX;
        }

        return $sum & 0xFFFF;
    }

    public static function commKey(int $key, int $session, int $ticks = 50): string
    {
        $k = 0;
        for ($i = 0; $i < 32; $i++) {
            $k = ($key & (1 << $i)) ? (($k << 1) | 1) : ($k << 1);
        }
        $k = ($k + $session) & 0xFFFFFFFF;
        $b = array_values(unpack('C4', pack('V', $k)));
        $b = [$b[0] ^ ord('Z'), $b[1] ^ ord('K'), $b[2] ^ ord('S'), $b[3] ^ ord('O')];
        $h = array_values(unpack('v2', pack('C4', ...$b)));
        $b = array_values(unpack('C4', pack('v2', $h[1], $h[0])));
        $t = 0xFF & $ticks;

        return pack('C4', $b[0] ^ $t, $b[1] ^ $t, $t, $b[3] ^ $t);
    }

    public static function decodeTime(int $t): string
    {
        $second = $t % 60;
        $t = intdiv($t, 60);
        $minute = $t % 60;
        $t = intdiv($t, 60);
        $hour = $t % 24;
        $t = intdiv($t, 24);
        $day = $t % 31 + 1;
        $t = intdiv($t, 31);
        $month = $t % 12 + 1;
        $year = intdiv($t, 12) + 2000;

        return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second);
    }

    public static function encodeTime(int $y, int $mo, int $d, int $h, int $mi, int $s): int
    {
        return (((($y % 100) * 12 * 31 + (($mo - 1) * 31) + $d - 1) * (24 * 60 * 60)) + ($h * 60 + $mi) * 60 + $s);
    }

    /**
     * Marcas del bloque leído: 4 bytes con el tamaño total y luego registros de 8, 16 o 40 bytes según el modelo.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function parseAttendance(string $raw, int $records): array
    {
        if (strlen($raw) < 4 || $records < 1) {
            return [];
        }
        $total = unpack('V', substr($raw, 0, 4))[1];
        $data = substr($raw, 4);
        $size = intdiv($total, $records);
        $out = [];
        if ($size === 8) {
            foreach (str_split($data, 8) as $r) {
                if (strlen($r) < 8) {
                    break;
                }
                $u = unpack('vuid/Cstatus/Vtime/Cpunch', $r);
                $out[] = [(string) $u['uid'], self::decodeTime($u['time'])];
            }
        } elseif ($size === 16) {
            foreach (str_split($data, 16) as $r) {
                if (strlen($r) < 16) {
                    break;
                }
                $u = unpack('Vuser/Vtime', $r);
                $out[] = [(string) $u['user'], self::decodeTime($u['time'])];
            }
        } else {
            foreach (str_split($data, 40) as $r) {
                if (strlen($r) < 40) {
                    break;
                }
                $user = trim(explode("\0", substr($r, 2, 24))[0]);
                $time = unpack('V', substr($r, 27, 4))[1];
                $out[] = [$user !== '' ? $user : (string) unpack('v', substr($r, 0, 2))[1], self::decodeTime($time)];
            }
        }

        return $out;
    }
}
