// js/setlists.js
// Sends the selected expo to get_setlists.php and puts the returned HTML
// into the div called setlist_response (same fetch pattern as Lecture 5).

function getSetlists() {
  const formData = new FormData(document.getElementById("setlist_form"));

  fetch("get_setlists.php", {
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
      document.getElementById("setlist_response").innerHTML = data; // Display the response
    })
    .catch((error) => {
      console.error("Error:", error);
      document.getElementById("setlist_response").innerHTML = "An error occurred.";
    });
}

// Changing the dropdown runs the fetch again (event listener, as in Lecture 7)
document.getElementById("expo").addEventListener("change", getSetlists);

// Reset puts the dropdown back to "All expos" and fetches again
document.getElementById("reset_btn").addEventListener("click", function () {
  document.getElementById("expo").value = "";
  getSetlists();
});

// Load all the setlists when the page first opens
getSetlists();
