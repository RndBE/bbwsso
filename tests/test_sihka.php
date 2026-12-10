<?php
/**
 * Cek payload & JWT integrasi SIHKA. Jalankan: php tests/test_sihka.php
 * Tanpa framework dan tanpa jaringan — library Sihka sengaja bebas DB/CI.
 */
define('BASEPATH', __DIR__);
require __DIR__ . '/../application/libraries/Sihka.php';

$logger = ['id_logger' => '10007', 'nama_lokasi' => 'PCH Batu Sondat'];
$params = [
    ['nama_parameter' => 'Rainfall', 'kolom_sensor' => 'sensor9'],
    ['nama_parameter' => 'Batt',     'kolom_sensor' => 'sensor3'],
    ['nama_parameter' => 'Kosong',   'kolom_sensor' => 'sensor5'],
    ['nama_parameter' => 'Rusak',    'kolom_sensor' => 'id; DROP'],
];
$row = ['waktu' => '2024-11-07 10:02:10', 'sensor9' => '3', 'sensor3' => '12.3', 'sensor5' => null, 'sensor6' => ''];
$params[] = ['nama_parameter' => 'KosongStr', 'kolom_sensor' => 'sensor6'];

$p = Sihka::payload($logger, $params, $row);

assert($p['uid'] === '10007', 'uid = id_logger');
assert($p['name'] === 'PCH Batu Sondat', 'name = nama lokasi');
assert($p['timestamp'] === '2024-11-07T10:02:10+07:00', 'timestamp ISO 8601 dengan offset WIB');
assert($p['sensor'] === [
    ['sensor_name' => 'Rainfall', 'value' => '3'],
    ['sensor_name' => 'Batt', 'value' => '12.3'],
], 'sensor NULL, string kosong, dan kolom tak sah dilewati; nilai jadi string');

// Debit turunan (nama "Debit*", kolom bisa sama dengan TMA) tidak boleh terkirim berisi nilai TMA
$p = Sihka::payload($logger, [
    ['nama_parameter' => 'Debit',       'kolom_sensor' => 'sensor1'],
    ['nama_parameter' => 'Water_Level', 'kolom_sensor' => 'sensor1'],
    ['nama_parameter' => 'Debit_Aliran_Sungai', 'kolom_sensor' => 'sensor2'],
], ['waktu' => '2024-11-07 10:02:10', 'sensor1' => '1.5', 'sensor2' => '0.3']);
assert($p['sensor'] === [['sensor_name' => 'Water_Level', 'value' => '1.5']], 'Debit* dilewati, TMA tetap terkirim');

// Dua parameter non-debit di kolom yang sama (kasus AFMR 10249) = ambigu, keduanya dilewati
$p = Sihka::payload($logger, [
    ['nama_parameter' => 'Luas_Penampang_Basah', 'kolom_sensor' => 'sensor1'],
    ['nama_parameter' => 'Flow_Velocity',        'kolom_sensor' => 'sensor1'],
    ['nama_parameter' => 'Elevasi_Muka_Air',     'kolom_sensor' => 'sensor2'],
], ['waktu' => '2024-11-07 10:02:10', 'sensor1' => '9', 'sensor2' => '4.2']);
assert($p['sensor'] === [['sensor_name' => 'Elevasi_Muka_Air', 'value' => '4.2']], 'kolom ganda ambigu dilewati');

// Nilai 0 adalah bacaan sah (tidak hujan), bukan kosong
$p = Sihka::payload($logger, $params, ['waktu' => '2024-11-07 10:02:10', 'sensor9' => 0]);
assert($p['sensor'] === [['sensor_name' => 'Rainfall', 'value' => '0']], 'nilai 0 tetap dikirim');

// JWT: bisa dibaca balik dengan key yang sama, dan ditolak dengan key lain
$token = jwt_encode($p, 'kunci-rahasia', 'HS256');
$balik = jwt_decode($token, 'kunci-rahasia');
assert($balik->uid === '10007', 'JWT round trip membawa uid');
try {
    jwt_decode($token, 'kunci-lain');
    assert(false, 'key salah harus ditolak');
} catch (UnexpectedValueException $e) {
    // diharapkan
}

// Daftar logger: 38, tanpa duplikat
assert(count(Sihka::$logger) === 38, '38 logger');
assert(count(array_unique(Sihka::$logger)) === 38, 'tanpa duplikat');

// Pemutus sirkuit: tanpa berkas = tidak jeda; sesudah mulai_jeda = jeda; lewat JEDA_DETIK = jalan lagi
$jeda = sys_get_temp_dir() . '/sihka_jeda_test_' . getmypid();
@unlink($jeda);
assert(Sihka::sedang_jeda($jeda) === false, 'tanpa berkas jeda: forward jalan');
Sihka::mulai_jeda($jeda);
assert(Sihka::sedang_jeda($jeda) === true, 'sesudah gagal/lambat: forward dilewati');
assert(Sihka::sedang_jeda($jeda, time() + Sihka::JEDA_DETIK - 1) === true, 'masih jeda tepat sebelum batas');
assert(Sihka::sedang_jeda($jeda, time() + Sihka::JEDA_DETIK + 1) === false, 'lewat batas: forward jalan lagi');
@unlink($jeda);
assert(Sihka::sedang_jeda('/tidak/ada/dir/sihka_jeda') === false, 'berkas tak bisa dibaca = pemutus nonaktif, bukan error');

echo "OK\n";
