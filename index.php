<?php
$message = "";
$downloadLink = "";

if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_FILES["sqlite_file"])) {
    $mysqlHost = $_POST['mysql_host'];
    $mysqlUser = $_POST['mysql_user'];
    $mysqlPass = $_POST['mysql_pass'];
    $mysqlDb = $_POST['mysql_db'];

    try {
        // 1. Proses Upload File SQLite
        $uploadDir = __DIR__ . '/'; 
        $fileName = basename($_FILES["sqlite_file"]["name"]);
        $sqlitePath = $uploadDir . "temp_" . time() . ".sqlite"; 

        if (!move_uploaded_file($_FILES["sqlite_file"]["tmp_name"], $sqlitePath)) {
            throw new Exception("Gagal mengupload file SQLite.");
        }

        // 2. Koneksi ke SQLite
        $sqlite = new PDO("sqlite:" . $sqlitePath);
        $sqlite->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        // 3. Koneksi ke MySQL
        $mysql = new PDO("mysql:host=$mysqlHost", $mysqlUser, $mysqlPass);
        $mysql->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $mysql->exec("CREATE DATABASE IF NOT EXISTS `$mysqlDb`");
        $mysql->exec("USE `$mysqlDb`");

        // 4. Ambil daftar tabel dari SQLite
        $tablesQuery = $sqlite->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'");
        $tables = $tablesQuery->fetchAll(PDO::FETCH_COLUMN);

        $tablesConverted = 0;
        $rowsConverted = 0;

        foreach ($tables as $table) {
            $columnsQuery = $sqlite->query("PRAGMA table_info(`$table`)");
            $columns = $columnsQuery->fetchAll(PDO::FETCH_ASSOC);

            // Deteksi Primary Key terlebih dahulu
            $pkColumns = [];
            foreach ($columns as $col) {
                if ($col['pk'] > 0) {
                    $pkColumns[] = $col['name'];
                }
            }

            $colDefs = [];
            $colNames = [];

            foreach ($columns as $col) {
                $name = $col['name'];
                $type = strtoupper($col['type'] ?? 'TEXT');
                $isPk = ($col['pk'] > 0);

                // Mapping Tipe Data Dasar
                $mysqlType = "TEXT"; 
                if (strpos($type, 'INT') !== false) {
                    $mysqlType = "INT";
                } elseif (strpos($type, 'CHAR') !== false || strpos($type, 'TEXT') !== false || strpos($type, 'CLOB') !== false) {
                    $mysqlType = "TEXT";
                } elseif (strpos($type, 'REAL') !== false || strpos($type, 'FLOA') !== false || strpos($type, 'DOUB') !== false) {
                    $mysqlType = "DOUBLE";
                } elseif (strpos($type, 'BLOB') !== false) {
                    $mysqlType = "LONGBLOB";
                } elseif ($type === '' || $type === 'NONE') {
                    $mysqlType = "TEXT";
                }

                // Logika Penanganan Primary Key yang Benar
                if ($isPk) {
                    if (count($pkColumns) === 1) {
                        // Jika PK cuma 1, cek apakah dia INT. Jika ya, jadikan Auto Increment
                        if ($mysqlType === "INT") {
                            $mysqlType = "INT AUTO_INCREMENT PRIMARY KEY";
                        } else {
                            // Jika bukan INT (misal VARCHAR), jadikan PK saja tanpa Auto Increment
                            // Catatan: MySQL butuh batasan panjang untuk PK VARCHAR, kita gunakan VARCHAR(255) sebagai aman
                            if ($mysqlType === "TEXT") $mysqlType = "VARCHAR(255)"; 
                            $mysqlType .= " PRIMARY KEY";
                        }
                    } else {
                        // Jika PK lebih dari 1 (Composite), biarkan tipe datanya standar. 
                        // Kita akan definisikan Primary Key di akhir CREATE TABLE.
                        if ($mysqlType === "TEXT") $mysqlType = "VARCHAR(255)"; 
                    }
                }

                $colDefs[] = "`$name` $mysqlType";
                $colNames[] = "`$name`";
            }

            $createSql = "CREATE TABLE IF NOT EXISTS `$table` (\n  " . implode(",\n  ", $colDefs);
            
            // Tambahkan deklarasi Composite Primary Key jika PK lebih dari 1
            if (count($pkColumns) > 1) {
                $pkString = implode("`, `", $pkColumns);
                $createSql .= ",\n  PRIMARY KEY (`$pkString`)";
            }

            $createSql .= "\n)";
            
            $mysql->exec("DROP TABLE IF EXISTS `$table`");
            $mysql->exec($createSql); // Eksekusi pembuatan tabel

            // Pindahkan Data
            $dataQuery = $sqlite->query("SELECT * FROM `$table`");
            $rows = $dataQuery->fetchAll(PDO::FETCH_ASSOC);

            if (count($rows) > 0) {
                $placeholders = implode(",", array_fill(0, count($colNames), "?"));
                $insertSql = "INSERT INTO `$table` (" . implode(", ", $colNames) . ") VALUES ($placeholders)";
                $stmt = $mysql->prepare($insertSql);

                foreach ($rows as $row) {
                    $stmt->execute(array_values($row));
                    $rowsConverted++;
                }
            }
            $tablesConverted++;
        }

        // 5. Generate file .sql (Dump file)
        $dumpFileName = $mysqlDb . "_dump_" . time() . ".sql";
        $dumpFilePath = $uploadDir . $dumpFileName;
        $dumpContent = "-- SQLite to MySQL Dump\n-- Database: $mysqlDb\n-- Tanggal: " . date('Y-m-d H:i:s') . "\n\n";

        $mysqlTablesQuery = $mysql->query("SHOW TABLES");
        while ($rowTable = $mysqlTablesQuery->fetch(PDO::FETCH_NUM)) {
            $tbName = $rowTable[0];
            $showCreate = $mysql->query("SHOW CREATE TABLE `$tbName`")->fetch(PDO::FETCH_NUM);
            
            $dumpContent .= "DROP TABLE IF EXISTS `$tbName`;\n";
            $dumpContent .= $showCreate[1] . ";\n\n";

            $rowsQuery = $mysql->query("SELECT * FROM `$tbName`");
            if ($rowsQuery->rowCount() > 0) {
                $dumpContent .= "INSERT INTO `$tbName` VALUES \n";
                $rowsData = [];
                while ($dataRow = $rowsQuery->fetch(PDO::FETCH_NUM)) {
                    $escapedValues = array_map(function($val) use ($mysql) {
                        return ($val === null) ? "NULL" : $mysql->quote($val);
                    }, $dataRow);
                    $rowsData[] = "(" . implode(",", $escapedValues) . ")";
                }
                $dumpContent .= implode(",\n", $rowsData) . ";\n\n";
            }
        }

        // Simpan file .sql
        file_put_contents($dumpFilePath, $dumpContent);

        // Hapus file sqlite sementara
        if (file_exists($sqlitePath)) {
            unlink($sqlitePath);
        }

        $message = "<div class='alert alert-success'><strong>Berhasil!</strong> $tablesConverted tabel dan $rowsConverted baris data berhasil di-convert.</div>";
        $downloadLink = "<a href='$dumpFileName' class='btn btn-success w-100 mb-3' download>📥 Download File $dumpFileName</a>";

    } catch (Exception $e) {
        $message = "<div class='alert alert-danger'><strong>Error:</strong> " . $e->getMessage() . "</div>";
    }
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>SQLite to MySQL Converter & Downloader</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
    <div class="container mt-5">
        <div class="row justify-content-center">
            <div class="col-md-8">
                <div class="card shadow">
                    <div class="card-header bg-dark text-white">
                        <h4 class="mb-0">SQLite to MySQL Converter</h4>
                    </div>
                    <div class="card-body">
                        <?= $message ?>
                        <?= $downloadLink ?>
                        
                        <form method="POST" action="" enctype="multipart/form-data">
                            <h5 class="mb-3 border-bottom pb-2">1. Upload File SQLite</h5>
                            <div class="mb-3">
                                <label class="form-label">Pilih file <code>.sqlite</code> atau <code>.db</code></label>
                                <input type="file" name="sqlite_file" class="form-control" accept=".sqlite,.db,.sqlite3" required>
                            </div>

                            <h5 class="mb-3 mt-4 border-bottom pb-2">2. Target MySQL (XAMPP)</h5>
                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label class="form-label">MySQL Host</label>
                                    <input type="text" name="mysql_host" class="form-control" value="localhost" required>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label class="form-label">Nama Database Tujuan</label>
                                    <input type="text" name="mysql_db" class="form-control" placeholder="db_hasil_convert" required>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label class="form-label">MySQL Username</label>
                                    <input type="text" name="mysql_user" class="form-control" value="root" required>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label class="form-label">MySQL Password</label>
                                    <input type="password" name="mysql_pass" class="form-control" placeholder="(Kosong jika default)">
                                </div>
                            </div>
                            
                            <button type="submit" class="btn btn-primary w-100 mt-3">Upload & Convert</button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
</body>
</html>