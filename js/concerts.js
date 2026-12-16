const form = document.getElementById("concert_form");
const output = document.getElementById("concert_response");

function updateConcertList() {
  const formData = new FormData(form);

  fetch("get_concerts.php", {
    method: "POST",
    body: formData,
  })
    .then((response) => {
      if (!response.ok) {
        throw new Error("Network response was not ok.");
      }
      return response.text();
    })
    .then((data) => {
      output.innerHTML = data;
    })
    .catch((error) => {
      console.error("Error:", error);
      output.innerHTML = "An error occurred.";
    });
}

form.addEventListener("change", updateConcertList);
form.addEventListener("submit", function (e) {
  e.preventDefault();
  updateConcertList();
});
document.getElementById("reset_btn").addEventListener("click", function () {
  form.reset();
  updateConcertList();
});

updateConcertList();
