<?php
// get_setlists.php
// Called by js/setlists.js. Returns only the HTML for the accordions, not a full page.
// POST parameter: expo (expo name, '' = all expos)

include 'dbconnect.php';     // defines $servername, $username, $password
$dbname = "miku_expo_db";    // set after the include so dbconnect.php can't override it

// Read the form value
$expo = isset($_POST['expo']) ? $_POST['expo'] : '';

$conn = new mysqli($servername, $username, $password, $dbname);
if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}
$conn->set_charset('utf8mb4');

// Prepared statement. The filter is ignored when its value is '' (i.e. "All expos").
// One row is returned per song, grouped by concert in date order.
$sql = "SELECT c.concert_id, c.concert_date, e.name AS expo,
               sl.position, s.title, s.producer
          FROM setlist_entries sl
          JOIN Concerts c ON c.concert_id = sl.concert_id
          JOIN Expos    e ON e.expo_id    = c.expo_id
          JOIN Songs    s ON s.song_id    = sl.song_id
         WHERE (? = '' OR e.name = ?)
         ORDER BY c.concert_date, c.concert_id, sl.position";

$stmt = $conn->prepare($sql);
$stmt->bind_param("ss", $expo, $expo);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows == 0) {
    echo "<p>No setlists found.</p>";
} else {
    echo "<div class='accordion' id='setlistAccordion'>";

    $current_concert = 0;   // the concert we are currently listing songs for

    while ($row = $result->fetch_assoc()) {

        // A different concert_id means a new accordion item
        if ($row['concert_id'] != $current_concert) {

            // Close the previous item (not needed before the very first one)
            if ($current_concert != 0) {
                echo "</tbody></table></div></div></div></div>";
            }

            $current_concert = $row['concert_id'];
            $collapse_id = "collapse" . $current_concert;
            $label = htmlspecialchars($row['expo']) . " - " . htmlspecialchars($row['concert_date']);

            // Accordion header (the clickable label)
            echo "<div class='accordion-item'>";
            echo "<h2 class='accordion-header'>";
            echo "<button class='accordion-button collapsed' type='button' data-bs-toggle='collapse' data-bs-target='#" . $collapse_id . "' aria-expanded='false' aria-controls='" . $collapse_id . "'>";
            echo $label;
            echo "</button></h2>";

            // Accordion body (the part that opens) with the table header
            echo "<div id='" . $collapse_id . "' class='accordion-collapse collapse' data-bs-parent='#setlistAccordion'>";
            echo "<div class='accordion-body'>";
            echo "<div class='table-responsive'>";
            echo "<table class='table table-striped table-hover align-middle'>";
            echo "<thead><tr><th>#</th><th>Song</th><th>Producer</th></tr></thead>";
            echo "<tbody>";
        }

        // One table row per song
        echo "<tr>";
        echo "<td>" . htmlspecialchars($row['position']) . "</td>";
        echo "<td>" . htmlspecialchars($row['title']) . "</td>";
        echo "<td>" . htmlspecialchars((string) $row['producer']) . "</td>";
        echo "</tr>";
    }

    // Close the last item, then the accordion
    echo "</tbody></table></div></div></div></div>";
    echo "</div>";
}

$stmt->close();
$conn->close();
?>
