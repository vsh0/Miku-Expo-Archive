function loginUser() {
  const formData = new FormData(document.getElementById("login"));

  fetch("login.php", {
    method: "POST",
    body: formData,
  })
    .then((response) => {
      if (response.ok) {
        return response.json();
      }
      throw new Error("Network response was not ok.");
    })
    .then((data) => {
      if (data.success) {
        // Show the message, display the username on the page, close the modal
        document.getElementById("login_response").innerHTML = data.message;
        document.getElementById("user_name").innerHTML =
          formData.get("username");
        closeModal();
      } else {
        // Login failed: show the error and keep the modal open
        document.getElementById("login_response").innerHTML = data.message;
      }
    })
    .catch((error) => {
      console.error("Error:", error);
    });

  return false; // stops the form reloading the page
}
// Sends the create user form to create_user.php and shows the result
function createUser() {
  const formData = new FormData(document.getElementById("miku_userForm"));

  fetch("create_user.php", {
    method: "POST",
    body: formData,
  })
    .then((response) => {
      if (response.ok) {
        return response.text();
      }
      throw new Error("Network response was not ok.");
    })
    .then((data) => {
      // show the message
      document.getElementById("login_response2").innerHTML = data;
    })
    .catch((error) => {
      console.error("Error:", error);
    });

  return false;
}

/*Show the login*/
let showLoginModal = () => {
  // Make the modal and the dark backdrop visible
  let modal = document.getElementById("login_modal");
  modal.style.display = "block";
  document.getElementById("backdrop").style.display = "block";

  modal_header = `
    <span class="close cursor" onclick="closeModal()">&times;</span>
    <img class="modal_logo" src="images/archive_logo.png" alt="Miku Expo Archive Login">
    <br>
    <div class="modal-content div-border">`;

  modal_content = `
            <form id="login" onsubmit="return loginUser()">
                <label for="username">Username:</label>
                <input type="text" id="username" name="username" required>
                <label for="password">Password:</label>
                <input type="password" id="password" name="password" required>
                <div class="div-border" id="buttons">
                    <input class="button1 btn btn-outline-light btn-lg rounded-pill" type="submit" value="Login">
                </div>
                <button type=button class="btn btn-outline-light rounded-pill" onclick="showCreateUserModal()">Create User</button>
            </form>

            <div class="div-border" id="login_response"><br></div>

            
            </div>
`;
  // Put the header and content into the modal
  modal.innerHTML = modal_header + modal_content;
};

/*Show the create user*/
let showCreateUserModal = () => {
  let modal = document.getElementById("login_modal");
  modal.style.display = "block";
  document.getElementById("backdrop").style.display = "block";

  modal_header = `<img class="modal_logo" src="images/archive_logo.png" alt="Miku Expo Archive Login">
    <span class="close cursor" onclick="closeModal()">&times;</span>
    <br>
    <div class="modal-content div-border">`;

  modal_content = `
             <form id="miku_userForm" onsubmit="return createUser()">
                    <label for="create_username">Username:</label>
                    <input type="text" id="create_username" name="username" required>

                    <label for="create_email">Email:</label>
                    <input type="text" id="create_email" name="email" required>

                    <label for="create_password">Password:</label>
                    <input type="password" id="create_password" name="password" required>

                    <div class="div-border" id="buttons">
                        <label>&nbsp;</label>
                        <input class="button1 btn btn-outline-light btn-lg rounded-pill" type="submit" value="Create User"><br>
                    </div>

                    <button class="btn btn-outline-light rounded-pill" onclick="showLoginModal()">Login</button>

                </form>
        <div class="div-border" id="login_response2"><br></div>

            

`;

  modal.innerHTML = modal_header + modal_content;
};

/* Close the login/create user content */
let closeModal = () => {
  document.getElementById("login_modal").style.display = "none";
  document.getElementById("backdrop").style.display = "none";
};

// Show the basket modal

let showShoppingBasket = () => {
  let modal = document.getElementById("basket_modal");
  modal.style.display = "block";
};

// Hide the basket modal
let closeBasketModal = () => {
  document.getElementById("basket_modal").style.display = "none";
};
