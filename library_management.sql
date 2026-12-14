DROP TABLE IF EXISTS test.issued_books;
DROP TABLE IF EXISTS test.members;
DROP TABLE IF EXISTS test.books;
DROP TABLE IF EXISTS test.users;

CREATE TABLE test.books (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(255) NOT NULL,
  author VARCHAR(255) NOT NULL,
  isbn VARCHAR(50) DEFAULT NULL,
  category VARCHAR(100) DEFAULT NULL,
  quantity INT NOT NULL DEFAULT 1,
  available INT NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE test.members (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  member_id VARCHAR(50) NOT NULL,
  name VARCHAR(150) NOT NULL,
  email VARCHAR(150) DEFAULT NULL,
  phone VARCHAR(20) DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY member_id (member_id)
);

CREATE TABLE test.issued_books (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  book_id INT NOT NULL,
  member_id INT NOT NULL,
  issue_date DATE NOT NULL,
  due_date DATE NOT NULL,
  return_date DATE DEFAULT NULL,
  status ENUM('issued','returned') DEFAULT 'issued',
  KEY book_id (book_id),
  KEY member_id (member_id)
);

CREATE TABLE test.users (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(100) NOT NULL,
  password VARCHAR(255) NOT NULL,
  role VARCHAR(50) DEFAULT 'admin',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY username (username)
);

INSERT INTO test.users (username, password, role)
VALUES
  ('JASMEEN', 'JAS995', 'admin'),
  ('student1', 'STU123', 'student')
ON DUPLICATE KEY UPDATE
  password = VALUES(password),
  role = VALUES(role);
