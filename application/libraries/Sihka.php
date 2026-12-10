<?php if (!defined('BASEPATH'))
    exit('No direct script access allowed');

require_once __DIR__ . '/../helpers/jwt_helper.php';

/**
 * Integrasi SIHKA (brand "beacon"): kirim data logger dari SERVER.
 *
 *   1. GET  {host}/key/beacon      -> key (teks)
 *   2. payload di-encode JWT HS256 dengan key itu
 *   3. POST {host}/server/beacon   body JSON {"token": "<jwt>"}  -> 201
 *
 * Kelas ini bebas DB/CI supaya payload bisa diuji: php tests/test_sihka.php
 */
class Sihka
{
    const ENV = 'beacon';

    // Host dari dokumen SIHKA (dev tunnel). Production: set env SIHKA_HOST, tanpa ubah kode.
    const HOST = 'https://sihka.dev-tunnels.id';

    /** Logger yang dikirim ke SIHKA. uid di SIHKA = id_logger (integrasi baru, uid bebas). */
    public static $logger = [
        '10007', '10044', '10045', '10048', '10049', '10050', '10051', '10052', '10053', '10054',
        '10055', '10056', '10062', '10063', '10064', '10065', '10066', '10067', '10068', '10069',
        '10070', '10071', '10072', '10073', '10074', '10093', '10117', '10118', '10119', '10120',
        '10121', '10122', '10151', '10152', '10211', '10223', '10250', '10249',
    ];

    /** Setelah SIHKA gagal atau lambat, forward dilewati selama ini (detik). */
    const JEDA_DETIK = 30;

    /** Forward (ambil key + kirim) yang lebih lama dari ini dianggap SIHKA lambat dan memicu jeda (detik). */
    const LAMBAT_DETIK = 2.0;

    /**
     * Pemutus sirkuit berbasis berkas: mtime $berkas = kapan jeda dimulai. Berkas dipakai bersama semua
     * worker FPM. Kalau berkas tidak bisa ditulis, pemutus tidak aktif (forward jalan terus, tetap ber-timeout).
     */
    public static function sedang_jeda($berkas, $sekarang = null)
    {
        clearstatcache(true, $berkas);
        $t = @filemtime($berkas);
        return $t !== false && (($sekarang === null ? time() : $sekarang) - $t) < self::JEDA_DETIK;
    }

    public static function mulai_jeda($berkas)
    {
        @touch($berkas);
    }

    public static function host()
    {
        $h = getenv('SIHKA_HOST');
        return rtrim($h ? $h : self::HOST, '/');
    }

    /**
     * Payload satu bacaan. Sensor yang kosong (NULL atau '') dilewati; 0 tetap dikirim.
     *
     * @param array $logger  ['id_logger', 'nama_lokasi']
     * @param array $params  baris parameter_sensor milik logger itu
     * @param array $row     satu baris tabel data: ['waktu', 'sensor1', ...]
     */
    public static function payload($logger, $params, $row)
    {
        // Parameter "Debit*" di app ini turunan (rating curve dari TMA), bukan kolom mentah:
        // mengirim nilai kolomnya berlabel debit = TMA salah label. Dilewati.
        // Kolom yang dipakai >1 parameter juga dilewati: tidak jelas nilainya milik yang mana.
        $pakai = [];
        foreach ($params as $p) {
            if (strpos($p['nama_parameter'], 'Debit') !== 0) {
                $pakai[$p['kolom_sensor']] = isset($pakai[$p['kolom_sensor']]) ? $pakai[$p['kolom_sensor']] + 1 : 1;
            }
        }

        $sensor = [];
        foreach ($params as $p) {
            $kolom = $p['kolom_sensor'];
            if (strpos($p['nama_parameter'], 'Debit') === 0 || $pakai[$kolom] > 1) {
                continue;
            }
            if (!preg_match('/^sensor\d{1,2}$/', $kolom) || !isset($row[$kolom]) || $row[$kolom] === '') {
                continue;
            }
            $sensor[] = ['sensor_name' => $p['nama_parameter'], 'value' => (string) $row[$kolom]];
        }

        // waktu di DB = WIB; ISO 8601 dengan offset, mis. 2024-11-07T10:02:10+07:00
        $waktu = new DateTime($row['waktu'], new DateTimeZone('Asia/Jakarta'));

        return [
            'uid' => (string) $logger['id_logger'],
            'name' => $logger['nama_lokasi'],
            'timestamp' => $waktu->format('c'),
            'sensor' => $sensor,
        ];
    }

    /** Key JWT dari SIHKA, atau null kalau gagal. */
    public static function ambil_key($host)
    {
        list($kode, $body) = self::http('GET', $host . '/key/' . self::ENV);
        $key = trim($body);
        return ($kode >= 200 && $kode < 300 && $key !== '') ? $key : null;
    }

    /** @return array [http_code, body] */
    public static function kirim($host, $key, $payload)
    {
        $token = jwt_encode($payload, $key, 'HS256');
        return self::http('POST', $host . '/server/' . self::ENV, json_encode(['token' => $token]));
    }

    private static function http($metode, $url, $json = null)
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 3,
            CURLOPT_CONNECTTIMEOUT => 2,
        ]);
        if ($metode === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        }
        $body = curl_exec($ch);
        $kode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$kode, $body === false ? '' : $body];
    }
}
