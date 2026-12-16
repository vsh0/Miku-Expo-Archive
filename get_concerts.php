<?php
include 'dbconnect.php';
$dbname = "miku_expo_db";

$conn = new mysqli($servername, $username, $password, $dbname);
if ($conn->connect_error) {
  die("Connection failed: " . $conn->connect_error);
}
#tells mysql to talk in utf-8 so japanese characters and emojis come thru correctly
$conn->set_charset('utf8mb4');

#each line reads a value sent by form via post, trims whitespace, and sets a default if not set. 
$expo    = isset($_POST['expo']) ? trim($_POST['expo']) : '';
$country = isset($_POST['country']) ? trim($_POST['country']) : '';
$sort    = isset($_POST['sort']) ? $_POST['sort'] : 'date_asc';

#if user picked newest first, sort by date descending, otherwise ascending. If dates are the same, sort by expo name, then concert_id to ensure consistent order.
$order_by = ($sort === 'date_desc')
  ? 'c.concert_date DESC, e.name, c.concert_id'
  : 'c.concert_date ASC, e.name, c.concert_id';

#empty containers for where clause
$where  = [];
$types  = '';
$params = [];

#if expo was chosen, add condition e.tour, add an s to the types string, and add the value to the params array. 
if ($expo !== '') {
  $where[]  = "e.tour = ?";
  $types   .= "s";
  $params[] = $expo;
}
#if country was chosen, add condition v.country, add an s to the types string, and add the value to the params array. 
if ($country !== '') {
  $where[]  = "v.country = ?";
  $types   .= "s";
  $params[] = $country;
}

#selects concert details and joins with matching expo and venue rows.
#AS changes name of columns in final table
$sql = "SELECT c.concert_date, e.tour AS expo, e.name AS event, v.name AS venue, v.city, v.country
          FROM Concerts c
          JOIN Expos  e ON e.expo_id  = c.expo_id
          JOIN Venues v ON v.venue_id = c.venue_id";


#if any filters were chosen, join then with AND and append a WHERE clause.
if (count($where) > 0) {
  $sql .= " WHERE " . implode(" AND ", $where);
}
#order by is always appended to the end of the query
$sql .= " ORDER BY $order_by";

#...params unpacks array into separate arguments for bind_param. 
#If no filters were chosen, bind_param is not called.
$stmt = $conn->prepare($sql);
if (count($params) > 0) {
  $stmt->bind_param($types, ...$params);
}
#run query, get results, count results, and check if any filters were used.
$stmt->execute();
$result = $stmt->get_result();
$count  = $result ? $result->num_rows : 0;
$filtered = ($expo !== '' || $country !== '');
?>
<!--prints number of concerts found and if any filters were used.
#s added if more than one result-->
<p class="text-mute"><?= $count ?> concert<?= $count === 1 ? '' : 's' ?><?= $filtered ? ' match your filters' : '' ?></p>

<!-- table html structure -->
<div class="table-responsive">
  <table class="table table-striped table-hover align-middle">
    <thead>
      <tr>
        <th>Date</th>
        <th>Expo</th>
        <th>Venue</th>
        <th>City</th>
        <th>Country</th>
      </tr>
    </thead>
    <tbody>
      <!-- if there are results, loop through each row and print the data in table cells.  -->
      <?php if ($result): ?>
        <?php while ($r = $result->fetch_assoc()): ?>
          <tr>
            <!-- strtotime turns the database date into a timestamp, date('j M Y', ...) formats it like "5 Mar 2025", and htmlspecialchars converts characters like < and " into safe HTML entities. -->
            <td class="text-nowrap"><?= htmlspecialchars(date('j M Y', strtotime($r['concert_date'])), ENT_QUOTES, 'UTF-8') ?></td>
            <td>
              <!-- htmlspecialchars prevents XSS attacks by escaping special characters. ENT_QUOTES escapes both single and double quotes. -->
              <?= htmlspecialchars($r['expo'], ENT_QUOTES, 'UTF-8') ?>
              
              <!-- adds expo name in smaller text below main expo name -->
              <div class="small text-mute"><?= htmlspecialchars($r['event'], ENT_QUOTES, 'UTF-8') ?></div>
              
            </td>
            <!-- if city or country is null, display empty string instead of "null" -->
            <td><?= htmlspecialchars($r['venue'], ENT_QUOTES, 'UTF-8') ?></td>
            <td><?= htmlspecialchars($r['city'] ?? '', ENT_QUOTES, 'UTF-8') ?></td>
            <td><?= htmlspecialchars($r['country'] ?? '', ENT_QUOTES, 'UTF-8') ?></td>
          </tr>
        <?php endwhile; ?>
      <?php endif; ?>
    </tbody>
  </table>
</div>
<?php
$stmt->close();
$conn->close();
?>
