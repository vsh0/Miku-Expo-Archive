<?php
include 'dbconnect.php';     // defines $servername, $username, $password
$dbname = "miku_expo_db";    // set after the include so dbconnect.php can't override it

$conn = new mysqli($servername, $username, $password, $dbname);
if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}
$conn->set_charset('utf8mb4');

// Expos that have at least one concert (newest first) for the dropdown
$sql = "SELECT e.name
          FROM Expos e JOIN Concerts c ON c.expo_id = e.expo_id
         GROUP BY e.name
         ORDER BY MAX(e.`year`) DESC, e.name";
$result1 = $conn->query($sql);

$conn->close();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Miku Expo Archive - Setlists</title>

    <!-- Bootstrap first, then our own stylesheet so it can override Bootstrap -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-yEPZ7jP9S0QKiUQ0m3jjsO4ProIW7wvR9gXkI7JOGa2XVsw53Yke2bsdkBbjmmiX" crossorigin="anonymous">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Jura:wght@300..700&display=swap" rel="stylesheet">
    <script src="https://kit.fontawesome.com/c3f25a57e4.js" crossorigin="anonymous"></script>
    <link rel="stylesheet" href="style.css">
</head>

<body>
    <nav class="navbar navbar-expand-lg fixed-top custom-navbar">
        <div class="container-fluid">
            <a class="navbar-brand" href="home.php"><img src="images/archive_logo.png" class="logo" alt="Miku Expo Archive"></a>
            <button class="navbar-toggler" type="button" data-bs-toggle="offcanvas" data-bs-target="#offcanvasNavbar" aria-controls="offcanvasNavbar" aria-label="Toggle navigation">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="offcanvas offcanvas-end" tabindex="-1" id="offcanvasNavbar" aria-labelledby="offcanvasNavbarLabel">
                <div class="offcanvas-header">
                    <h5 class="offcanvas-title" id="offcanvasNavbarLabel">Miku Expo Archive</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close"></button>
                </div>
                <div class="offcanvas-body">
                    <ul class="navbar-nav justify-content-end flex-grow-1 pe-3">
                        <li class="nav-item">
                            <a class="nav-link" href="concerts.php">Concerts</a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link active" aria-current="page" href="setlists.php">Setlists</a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" href="merchandise.php">Merchandise</a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" href="account.php"><i class="fa-regular fa-user" style="color: #3afffc;"></i></a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" href="basket.php"><i class="fa-solid fa-cart-shopping" style="color: #3afffc;"></i></a>
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </nav>

    <div class="container py-4">
        <h1 class="mb-4">Miku Expo Setlists</h1>

        <form id="setlist_form" class="row g-3 align-items-end mb-4">

            <!-- DROP DOWN MENU FOR EXPOS -->
            <div class="col-12 col-md-6">
                <label for="expo" class="form-label">Expo</label>
                <select name="expo" id="expo" class="form-select">
                    <option value="">All expos</option>
                    <?php
                    while ($row = $result1->fetch_assoc()) {
                        $e = htmlspecialchars($row["name"]);
                        echo "<option value=\"" . $e . "\">" . $e . "</option>";
                    }
                    ?>
                </select>
            </div>

            <div class="col-12 col-md-2">
                <button type="button" id="reset_btn" class="btn btn-outline-secondary">Reset</button>
            </div>
        </form>

        <!-- get_setlists.php puts the accordions here -->
        <div id="setlist_response"></div>
    </div>

    <footer class="py-4 mt-4">
        <ul class="nav justify-content-center pb-3 mb-3 border-bottom">
            <li class="nav-item"><a href="concerts.php" class="nav-link px-2">Concerts</a></li>
            <li class="nav-item"><a href="setlists.php" class="nav-link px-2">Setlists</a></li>
            <li class="nav-item"><a href="merchandise.php" class="nav-link px-2">Merchandise</a></li>
        </ul>
        <p class="text-center mb-0">&copy; 2026 Miku Expo Archive. All rights reserved.</p>
    </footer>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/js/bootstrap.bundle.min.js" integrity="sha384-WyOxWvTyr1QaMPfiPJSv76iReVthorl5uWlFtZPyK0IEB0hGzo9y5Bp9mYanr8Bu" crossorigin="anonymous"></script>
    <script src="js/setlists.js"></script>
</body>
</html>
