<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');

const FAKTOR_DASAR = 9.585 / 40;
const FAKTOR_EMISI = [
    'EV Pribadi / Transportasi Listrik Online' => 0.12425,
    'Bus Listrik / Transjakarta / Transportasi Umum' => 0.12425,
    'Jalan Kaki / Sepeda' => 0.0,
];

function jsonResponse(int $statusCode, bool $success, string $message, array $data = []): void
{
    http_response_code($statusCode);
    echo json_encode([
        'success' => $success,
        'message' => $message,
        'data' => $data,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

function getJsonBody(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        return [];
    }

    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        jsonResponse(400, false, 'Body JSON tidak valid.');
    }

    return $decoded;
}

function calculateEmission(string $transport, float $jarak): array
{
    if (!array_key_exists($transport, FAKTOR_EMISI)) {
        jsonResponse(422, false, 'Pilihan transportasi tidak valid.');
    }

    if (!is_finite($jarak) || $jarak <= 0) {
        jsonResponse(422, false, 'Jarak harus lebih dari 0.');
    }

    $emisi = FAKTOR_EMISI[$transport];
    $emisiDikeluarkan = $emisi * $jarak;
    $emisiDasar = $jarak * FAKTOR_DASAR;
    $penghematan = $transport === 'Jalan Kaki / Sepeda'
        ? $emisiDasar
        : $emisiDasar - $emisiDikeluarkan;

    return [
        'emisi' => round($emisi, 5),
        'emisi_dikeluarkan' => round($emisiDikeluarkan, 5),
        'penghematan' => round($penghematan, 5),
    ];
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    $pdo = getPdo();

    if ($method === 'GET') {
        $stmt = $pdo->query('SELECT id, nama, transport, jarak, emisi, emisi_dikeluarkan, penghematan, created_at, updated_at FROM submissions ORDER BY id DESC');
        $rows = $stmt->fetchAll();
        jsonResponse(200, true, 'OK', $rows ?: []);
    }

    if ($method === 'POST') {
        $payload = getJsonBody();

        $nama = trim((string)($payload['nama'] ?? ''));
        $transport = trim((string)($payload['transport'] ?? ''));
        $jarak = (float)($payload['jarak'] ?? 0);

        if ($nama === '') {
            jsonResponse(422, false, 'Nama wajib diisi.');
        }

        $calc = calculateEmission($transport, $jarak);

        $stmt = $pdo->prepare('INSERT INTO submissions (nama, transport, jarak, emisi, emisi_dikeluarkan, penghematan) VALUES (:nama, :transport, :jarak, :emisi, :emisi_dikeluarkan, :penghematan)');
        $stmt->execute([
            ':nama' => $nama,
            ':transport' => $transport,
            ':jarak' => round($jarak, 2),
            ':emisi' => $calc['emisi'],
            ':emisi_dikeluarkan' => $calc['emisi_dikeluarkan'],
            ':penghematan' => $calc['penghematan'],
        ]);

        $id = (int)$pdo->lastInsertId();
        jsonResponse(201, true, 'Data berhasil disimpan.', ['id' => $id]);
    }

    if ($method === 'PUT') {
        $payload = getJsonBody();

        $id = (int)($payload['id'] ?? 0);
        $nama = trim((string)($payload['nama'] ?? ''));
        $transport = trim((string)($payload['transport'] ?? ''));
        $jarak = (float)($payload['jarak'] ?? 0);

        if ($id <= 0) {
            jsonResponse(422, false, 'ID tidak valid.');
        }

        if ($nama === '') {
            jsonResponse(422, false, 'Nama wajib diisi.');
        }

        $calc = calculateEmission($transport, $jarak);

        $stmt = $pdo->prepare('UPDATE submissions SET nama = :nama, transport = :transport, jarak = :jarak, emisi = :emisi, emisi_dikeluarkan = :emisi_dikeluarkan, penghematan = :penghematan WHERE id = :id');
        $stmt->execute([
            ':id' => $id,
            ':nama' => $nama,
            ':transport' => $transport,
            ':jarak' => round($jarak, 2),
            ':emisi' => $calc['emisi'],
            ':emisi_dikeluarkan' => $calc['emisi_dikeluarkan'],
            ':penghematan' => $calc['penghematan'],
        ]);

        if ($stmt->rowCount() === 0) {
            jsonResponse(404, false, 'Data tidak ditemukan atau tidak ada perubahan.');
        }

        jsonResponse(200, true, 'Data berhasil diperbarui.');
    }

    if ($method === 'DELETE') {
        $isDeleteAll = isset($_GET['all']) && $_GET['all'] === '1';

        if ($isDeleteAll) {
            $pdo->exec('DELETE FROM submissions');
            jsonResponse(200, true, 'Semua data berhasil dihapus.');
        }

        $payload = getJsonBody();
        $id = (int)($payload['id'] ?? 0);

        if ($id <= 0) {
            jsonResponse(422, false, 'ID tidak valid.');
        }

        $stmt = $pdo->prepare('DELETE FROM submissions WHERE id = :id');
        $stmt->execute([':id' => $id]);

        if ($stmt->rowCount() === 0) {
            jsonResponse(404, false, 'Data tidak ditemukan.');
        }

        jsonResponse(200, true, 'Data berhasil dihapus.');
    }

    jsonResponse(405, false, 'Method tidak didukung.');
} catch (PDOException $error) {
    jsonResponse(500, false, 'Koneksi database gagal: ' . $error->getMessage());
} catch (Throwable $error) {
    jsonResponse(500, false, 'Terjadi kesalahan: ' . $error->getMessage());
}
