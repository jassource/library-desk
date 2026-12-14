<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

$allowedOrigin = getenv('APP_ORIGIN') ?: '*';
header("Access-Control-Allow-Origin: {$allowedOrigin}");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];

function newMemberId(): string
{
    return 'M' . strtoupper(bin2hex(random_bytes(4)));
}

function verifyPassword(string $inputPass, string $storedPass): bool
{
    if ($storedPass === '') {
        return false;
    }
    $info = password_get_info($storedPass);
    if (!empty($info['algo'])) {
        return password_verify($inputPass, $storedPass);
    }
    return hash_equals($storedPass, $inputPass);
}

function ensureSchema(PDO $pdo): void
{
    $flag = sys_get_temp_dir() . '/library_schema_v2.flag';
    if (is_file($flag)) {
        return;
    }

    $ok = (int) $pdo->query("
        SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'books'
          AND COLUMN_NAME = 'id' AND EXTRA LIKE '%auto_increment%'
    ")->fetchColumn();

    if ($ok === 0) {
        foreach (['issued_books', 'members', 'books'] as $t) {
            $pdo->exec("DROP TABLE IF EXISTS `$t`");
        }
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS books (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(255) NOT NULL,
        author VARCHAR(255) NOT NULL,
        isbn VARCHAR(50) DEFAULT NULL,
        category VARCHAR(100) DEFAULT NULL,
        quantity INT NOT NULL DEFAULT 1,
        available INT NOT NULL DEFAULT 1,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS members (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        member_id VARCHAR(50) NOT NULL,
        name VARCHAR(150) NOT NULL,
        email VARCHAR(150) DEFAULT NULL,
        phone VARCHAR(20) DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY member_id (member_id)
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS issued_books (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        book_id INT NOT NULL,
        member_id INT NOT NULL,
        issue_date DATE NOT NULL,
        due_date DATE NOT NULL,
        return_date DATE DEFAULT NULL,
        status ENUM('issued','returned') DEFAULT 'issued',
        KEY book_id (book_id),
        KEY member_id (member_id)
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS users (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(100) NOT NULL,
        password VARCHAR(255) NOT NULL,
        role VARCHAR(50) DEFAULT 'admin',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY username (username)
    )");

    @file_put_contents($flag, '1');
}

try {
    $pdo = db();
    ensureSchema($pdo);

    // Login for both Admin and Student
    if ($method === 'POST' && $action === 'login') {
        $data = requestData();
        $u = trim((string) ($data['username'] ?? ''));
        $p = (string) ($data['password'] ?? '');

        if ($u === '' || $p === '') {
            jsonResponse(['success' => false, 'message' => 'Username and password are required.'], 422);
        }

        $stmt = $pdo->prepare("SELECT id, username, password, role FROM users WHERE username = ? LIMIT 1");
        $stmt->execute([$u]);
        $user = $stmt->fetch();

        if ($user && verifyPassword($p, (string) $user['password'])) {
            $role = strtolower((string) ($user['role'] ?? 'student')) === 'admin' ? 'admin' : 'student';
            $_SESSION['user_id'] = (int) $user['id'];
            $_SESSION['username'] = (string) $user['username'];
            $_SESSION['role'] = $role;

            jsonResponse([
                'success' => true,
                'message' => 'Login successful.',
                'username' => (string) $user['username'],
                'role' => $role,
            ]);
        }

        $envUser = getenv('ADMIN_USER') ?: '';
        $envPass = getenv('ADMIN_PASS') ?: '';
        if ($envUser !== '' && $envPass !== '' && hash_equals($envUser, $u) && hash_equals($envPass, $p)) {
            $_SESSION['username'] = $u;
            $_SESSION['role'] = 'admin';
            jsonResponse([
                'success' => true,
                'message' => 'Login successful.',
                'username' => $u,
                'role' => 'admin',
            ]);
        }

        jsonResponse(['success' => false, 'message' => 'Wrong username or password.'], 401);
    }

    // Dashboard totals + available books count
    if ($method === 'GET' && $action === 'stats') {
        $stats = $pdo->query("
            SELECT
                COUNT(*) AS total_books,
                SUM(available <= 0) AS issued_books,
                SUM(available > 0) AS available_books,
                COALESCE(SUM(GREATEST(available, 0)), 0) AS available_copies
            FROM books
        ")->fetch();

        $stats['readers'] = (int) $pdo->query("SELECT COUNT(*) FROM members")->fetchColumn();

        foreach (['total_books', 'issued_books', 'available_books', 'available_copies', 'readers'] as $key) {
            $stats[$key] = (int) ($stats[$key] ?? 0);
        }

        jsonResponse(['success' => true, 'data' => $stats]);
    }

    // Complete book list with current issue details
    if ($method === 'GET' && $action === 'books') {
        $stmt = $pdo->query("
            SELECT b.id AS book_id,
                   b.title AS book_name,
                   b.author,
                   b.category AS genre,
                   b.quantity,
                   b.available,
                   IF(b.available > 0, 'Available', 'Issued') AS status,
                   m.name AS reader_name,
                   ib.issue_date,
                   ib.return_date
            FROM books b
            LEFT JOIN issued_books ib
              ON ib.book_id = b.id AND ib.status = 'issued'
            LEFT JOIN members m
              ON m.id = ib.member_id
            ORDER BY b.id DESC
        ");
        jsonResponse(['success' => true, 'data' => $stmt->fetchAll()]);
    }

    // Add a new book
    if ($method === 'POST' && $action === 'add-book') {
        $data = requestData();
        $bookName = trim((string) ($data['book_name'] ?? ''));
        $author = trim((string) ($data['author'] ?? ''));
        $genre = trim((string) ($data['genre'] ?? ''));

        if ($author === '') {
            $author = 'Not specified';
        }
        if ($bookName === '' || $genre === '') {
            jsonResponse(['success' => false, 'message' => 'Book name and genre are required.'], 422);
        }

        $stmt = $pdo->prepare("
            INSERT INTO books (title, author, category, quantity, available)
            VALUES (:title, :author, :category, 1, 1)
        ");
        $stmt->execute([
            ':title' => $bookName,
            ':author' => $author,
            ':category' => $genre,
        ]);

        jsonResponse([
            'success' => true,
            'message' => 'Book added successfully.',
            'book_id' => (int) $pdo->lastInsertId(),
        ], 201);
    }

    // Register a reader
    if ($method === 'POST' && $action === 'add-reader') {
        $data = requestData();
        $readerName = trim((string) ($data['reader_name'] ?? ''));
        $email = trim((string) ($data['email'] ?? ''));
        $phone = trim((string) ($data['phone'] ?? ''));

        if ($readerName === '') {
            jsonResponse(['success' => false, 'message' => 'Reader name is required.'], 422);
        }

        $stmt = $pdo->prepare("
            INSERT INTO members (member_id, name, email, phone)
            VALUES (:member_id, :name, :email, :phone)
        ");
        $stmt->execute([
            ':member_id' => newMemberId(),
            ':name' => $readerName,
            ':email' => $email !== '' ? $email : null,
            ':phone' => $phone !== '' ? $phone : null,
        ]);

        jsonResponse([
            'success' => true,
            'message' => 'Reader registered successfully.',
            'reader_id' => (int) $pdo->lastInsertId(),
        ], 201);
    }

    // Issue a book to a reader. Reader is created if not already registered.
    if ($method === 'POST' && $action === 'issue-book') {
        $data = requestData();
        $bookId = filter_var($data['book_id'] ?? null, FILTER_VALIDATE_INT);
        $readerName = trim((string) ($data['reader_name'] ?? ''));

        if (!$bookId || $readerName === '') {
            jsonResponse(['success' => false, 'message' => 'Valid book_id and reader_name are required.'], 422);
        }

        $pdo->beginTransaction();

        $bookStmt = $pdo->prepare("SELECT id, available FROM books WHERE id = ? FOR UPDATE");
        $bookStmt->execute([$bookId]);
        $book = $bookStmt->fetch();

        if (!$book) {
            $pdo->rollBack();
            jsonResponse(['success' => false, 'message' => 'Book not found.'], 404);
        }
        if ((int) $book['available'] <= 0) {
            $pdo->rollBack();
            jsonResponse(['success' => false, 'message' => 'This book is already issued.'], 409);
        }

        $memberStmt = $pdo->prepare("SELECT id FROM members WHERE name = ? LIMIT 1");
        $memberStmt->execute([$readerName]);
        $memberId = $memberStmt->fetchColumn();

        if (!$memberId) {
            $insertMember = $pdo->prepare("INSERT INTO members (member_id, name) VALUES (?, ?)");
            $insertMember->execute([newMemberId(), $readerName]);
            $memberId = (int) $pdo->lastInsertId();
        }

        $issueStmt = $pdo->prepare("
            INSERT INTO issued_books (book_id, member_id, issue_date, due_date, status)
            VALUES (?, ?, CURDATE(), DATE_ADD(CURDATE(), INTERVAL 14 DAY), 'issued')
        ");
        $issueStmt->execute([$bookId, $memberId]);

        $pdo->prepare("UPDATE books SET available = available - 1 WHERE id = ?")
            ->execute([$bookId]);

        $pdo->commit();
        jsonResponse(['success' => true, 'message' => 'Book issued successfully.']);
    }

    // Return a currently issued book
    if ($method === 'POST' && $action === 'return-book') {
        $data = requestData();
        $bookId = filter_var($data['book_id'] ?? null, FILTER_VALIDATE_INT);

        if (!$bookId) {
            jsonResponse(['success' => false, 'message' => 'Valid book_id is required.'], 422);
        }

        $pdo->beginTransaction();

        $issueStmt = $pdo->prepare("
            SELECT id FROM issued_books
            WHERE book_id = ? AND status = 'issued'
            ORDER BY id DESC LIMIT 1 FOR UPDATE
        ");
        $issueStmt->execute([$bookId]);
        $issueId = $issueStmt->fetchColumn();

        if (!$issueId) {
            $pdo->rollBack();
            jsonResponse(['success' => false, 'message' => 'No active issue record found for this book.'], 404);
        }

        $pdo->prepare("UPDATE issued_books SET status = 'returned', return_date = CURDATE() WHERE id = ?")
            ->execute([$issueId]);
        $pdo->prepare("UPDATE books SET available = LEAST(quantity, available + 1) WHERE id = ?")
            ->execute([$bookId]);

        $pdo->commit();
        jsonResponse(['success' => true, 'message' => 'Book returned successfully.']);
    }

    // Delete a book only if it is not currently issued
    if ($method === 'DELETE' && $action === 'delete-book') {
        $bookId = filter_var($_GET['book_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$bookId) {
            jsonResponse(['success' => false, 'message' => 'Valid book_id is required.'], 422);
        }

        $stmt = $pdo->prepare("SELECT id FROM books WHERE id = ?");
        $stmt->execute([$bookId]);
        if (!$stmt->fetch()) {
            jsonResponse(['success' => false, 'message' => 'Book not found.'], 404);
        }

        $active = $pdo->prepare("SELECT COUNT(*) FROM issued_books WHERE book_id = ? AND status = 'issued'");
        $active->execute([$bookId]);
        if ((int) $active->fetchColumn() > 0) {
            jsonResponse(['success' => false, 'message' => 'Return this book before deleting it.'], 409);
        }

        $pdo->prepare("DELETE FROM issued_books WHERE book_id = ?")->execute([$bookId]);
        $pdo->prepare("DELETE FROM books WHERE id = ?")->execute([$bookId]);
        jsonResponse(['success' => true, 'message' => 'Book deleted successfully.']);
    }

    // All readers with the number of books they currently hold
    if ($method === 'GET' && $action === 'readers') {
        $stmt = $pdo->query("
            SELECT m.id AS reader_id,
                   m.name AS reader_name,
                   m.email,
                   m.phone,
                   m.created_at,
                   COUNT(ib.id) AS books_issued
            FROM members m
            LEFT JOIN issued_books ib
              ON ib.member_id = m.id AND ib.status = 'issued'
            GROUP BY m.id, m.name, m.email, m.phone, m.created_at
            ORDER BY m.id DESC
        ");
        jsonResponse(['success' => true, 'data' => $stmt->fetchAll()]);
    }

    // Full issue/return history
    if ($method === 'GET' && $action === 'records') {
        $stmt = $pdo->query("
            SELECT ib.id AS issue_id,
                   b.id AS book_id,
                   b.title AS book_name,
                   m.name AS reader_name,
                   ib.issue_date,
                   ib.return_date,
                   CONCAT(UPPER(SUBSTRING(ib.status, 1, 1)), SUBSTRING(ib.status, 2)) AS status
            FROM issued_books ib
            JOIN books b ON b.id = ib.book_id
            JOIN members m ON m.id = ib.member_id
            ORDER BY ib.id DESC
        ");
        jsonResponse(['success' => true, 'data' => $stmt->fetchAll()]);
    }

    jsonResponse([
        'success' => false,
        'message' => 'Unknown action. Try login, readers, records, stats, books, add-book, add-reader, issue-book, return-book or delete-book.'
    ], 404);

} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log((string) $e, 4);
    jsonResponse(['success' => false, 'message' => 'Server/database error. Check Render logs and database settings.'], 500);
}
