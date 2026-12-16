<!DOCTYPE html>
<html>

<head>
    <title>Creating Database Tables</title>
</head>

<body>

<?php
include 'dbconnect.php';   // defines $servername, $username, $password

$dbname = "miku_expo_db";  // dbseeder.php uses the same name

$conn = new mysqli($servername, $username, $password);
if ($conn->connect_error) {
  die("Connection failed: " . $conn->connect_error);
}

// Runs one statement and reports the result (works with or without mysqli exceptions).
function run(mysqli $conn, string $sql, string $okMessage): void
{
  try {
    if ($conn->query($sql) === TRUE) {
      echo $okMessage . "<br>";
    } else {
      echo "Error: " . htmlspecialchars($conn->error) . "<br>";
    }
  } catch (mysqli_sql_exception $e) {
    echo "Error: " . htmlspecialchars($e->getMessage()) . "<br>";
  }
}

// Drop and create the database
run($conn, "DROP DATABASE IF EXISTS $dbname;", "Old database dropped (if it existed)");
run($conn, "CREATE DATABASE $dbname CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;", "Database created successfully");
$conn->select_db($dbname);
$conn->set_charset("utf8mb4");


// ---------------------------------------------------------------
// Tables (parents first, so the foreign keys resolve)
// ---------------------------------------------------------------

run($conn, "CREATE TABLE Users (
  user_id INT AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(50) UNIQUE NOT NULL,
  email VARCHAR(100) UNIQUE NOT NULL,
  password VARCHAR(255) NOT NULL,
  is_admin TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;", "Table Users created successfully");


run($conn, "CREATE TABLE Expos (
  expo_id INT AUTO_INCREMENT PRIMARY KEY,
  vocadb_id INT NULL UNIQUE,
  name VARCHAR(150) NOT NULL,
  `year` SMALLINT NOT NULL,
  description TEXT NULL,
  image_url VARCHAR(255) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;", "Table Expos created successfully");


run($conn, "CREATE TABLE Venues (
  venue_id INT AUTO_INCREMENT PRIMARY KEY,
  vocadb_id INT NULL UNIQUE,
  name VARCHAR(150) NOT NULL,
  address VARCHAR(255) NULL,
  country VARCHAR(100) NULL,
  latitude DECIMAL(9, 6) NULL,
  longitude DECIMAL(9, 6) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;", "Table Venues created successfully");


run($conn, "CREATE TABLE Concerts (
  concert_id INT AUTO_INCREMENT PRIMARY KEY,
  expo_id INT NOT NULL,
  venue_id INT NOT NULL,
  concert_date DATE NOT NULL,
  notes TEXT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_concert (expo_id, venue_id, concert_date),
  FOREIGN KEY (expo_id) REFERENCES Expos(expo_id) ON DELETE CASCADE,
  FOREIGN KEY (venue_id) REFERENCES Venues(venue_id) ON DELETE RESTRICT
) ENGINE=InnoDB;", "Table Concerts created successfully");


run($conn, "CREATE TABLE Songs (
  song_id INT AUTO_INCREMENT PRIMARY KEY,
  vocadb_id INT NULL UNIQUE,
  title VARCHAR(200) NOT NULL,
  producer VARCHAR(150) NULL,
  notes VARCHAR(255) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;", "Table Songs created successfully");


run($conn, "CREATE TABLE Setlist_entries (
  entry_id INT AUTO_INCREMENT PRIMARY KEY,
  concert_id INT NOT NULL,
  song_id INT NOT NULL,
  position SMALLINT NOT NULL,
  is_encore TINYINT(1) NOT NULL DEFAULT 0,
  notes VARCHAR(255) NULL,
  UNIQUE KEY uq_setlist_position (concert_id, position),
  FOREIGN KEY (concert_id) REFERENCES Concerts(concert_id) ON DELETE CASCADE,
  FOREIGN KEY (song_id) REFERENCES Songs(song_id) ON DELETE RESTRICT
) ENGINE=InnoDB;", "Table Setlist_entries created successfully");


run($conn, "CREATE TABLE Merchandise (
  merchandise_id INT AUTO_INCREMENT PRIMARY KEY,
  expo_id INT NOT NULL,
  name VARCHAR(150) NOT NULL,
  price DECIMAL(10, 2) NOT NULL,
  merch_quantity INT NOT NULL DEFAULT 0,
  FOREIGN KEY (expo_id) REFERENCES Expos(expo_id) ON DELETE CASCADE
) ENGINE=InnoDB;", "Table Merchandise created successfully");


run($conn, "CREATE TABLE Orders (
  order_id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  order_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  total_amount DECIMAL(10, 2) NOT NULL,
  FOREIGN KEY (user_id) REFERENCES Users(user_id) ON DELETE CASCADE
) ENGINE=InnoDB;", "Table Orders created successfully");


run($conn, "CREATE TABLE Order_Items (
  order_item_id INT AUTO_INCREMENT PRIMARY KEY,
  order_id INT NOT NULL,
  merchandise_id INT NOT NULL,
  quantity INT NOT NULL,
  subtotal DECIMAL(10, 2) NOT NULL,
  FOREIGN KEY (order_id) REFERENCES Orders(order_id) ON DELETE CASCADE,
  FOREIGN KEY (merchandise_id) REFERENCES Merchandise(merchandise_id) ON DELETE CASCADE
) ENGINE=InnoDB;", "Table Order_Items created successfully");

echo "<br>Done. Now run dbseeder.php to fill the tables.<br>";

$conn->close();
?>

</body>
</html>
