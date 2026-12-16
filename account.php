<?php session_start(); ?>


<!doctype html>
<html lang="en">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Account page</title>
    
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-yEPZ7jP9S0QKiUQ0m3jjsO4ProIW7wvR9gXkI7JOGa2XVsw53Yke2bsdkBbjmmiX" crossorigin="anonymous">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Jura:wght@300..700&display=swap" rel="stylesheet"> <script src="https://kit.fontawesome.com/c3f25a57e4.js" crossorigin="anonymous"></script>
    <link rel="stylesheet" href="style.css?v=3">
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
                            <a class="nav-link" href="setlists.php">Setlists</a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" href="merchandise.php">Merchandise</a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link nav-link active" aria-current="page" href="account.php"><i class="fa-regular fa-user"></i></a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" href="basket.php"><i class="fa-solid fa-cart-shopping"></i></a>
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </nav>

    <div class="pagehead" style="background-image: url(images/banner_miku_2.png);">
        <div class="align-items-center p-5">
            <div class="text-left text-white">
                <h1 class="display-1">Account</h1>
                <p class="lead text-left">
                    Login in or create an account.
                </p>
            </div>
        </div>
    </div>


    <div id="backdrop"></div>

    <div class="login-container p-5">
        <span id="user_name">
            <?php
            if (isset($_SESSION["username"]) && !empty($_SESSION["username"])) {
                echo htmlspecialchars($_SESSION["username"]);
            }
            ?>
        </span><br>
        <button class="btn btn-outline-light btn-lg rounded-pill" onclick="showLoginModal()">Login</button>
        <button class="btn btn-outline-light btn-lg rounded-pill" onclick="showCreateUserModal()">Create User</button>
    </div>
    <div id="login_modal" class="box3 div-border div-no-border form-container"></div>


     
<footer class="py-4 mt-4">
    <ul class="nav justify-content-center pb-3 mb-3 border-bottom">
        <li class="nav-item"><a href="concerts.php" class="nav-link px-2">Concerts</a></li>
        <li class="nav-item"><a href="setlists.php" class="nav-link px-2">Setlists</a></li>
        <li class="nav-item"><a href="merchandise.php" class="nav-link px-2">Merchandise</a></li>
    </ul>
    <p class="text-center mb-0">&copy; 2026 Miku Expo Archive. All rights reserved.</p>
</footer>
    
    

   <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/js/bootstrap.bundle.min.js" integrity="sha384-WyOxWvTyr1QaMPfiPJSv76iReVthorl5uWlFtZPyK0IEB0hGzo9y5Bp9mYanr8Bu" crossorigin="anonymous"></script>
    <script src="js/utils.js"></script>
    
</body>
</html>