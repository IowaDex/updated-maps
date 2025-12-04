<?php
include 'db_connect.php';

// Business stats mirrored from admonBusOverview
$totalOperating = $conn->query("SELECT COUNT(*) AS cnt FROM business_accounts WHERE is_verified = 1")->fetch_assoc()['cnt'];
$totalDisabled  = $conn->query("SELECT COUNT(*) AS cnt FROM business_accounts WHERE is_verified = 0")->fetch_assoc()['cnt'];
$totalBusinesses = $conn->query("SELECT COUNT(*) AS cnt FROM business_accounts")->fetch_assoc()['cnt'];

// ✅ Add Place
if(isset($_POST['submit'])) {
    $name = $_POST['name'];
    $street = $_POST['street'];
    $category = $_POST['category'];
    $description = $_POST['description'];
    $latitude = $_POST['latitude'];
    $longitude = $_POST['longitude'];

    $photoName = null;
    if(!empty($_FILES['photo']['name'])) {
        $uploadDir = "uploads/";
        if(!is_dir($uploadDir)) mkdir($uploadDir);
        $photoName = time()."_".basename($_FILES['photo']['name']);
        move_uploaded_file($_FILES['photo']['tmp_name'], $uploadDir.$photoName);
    }

    $sql = "INSERT INTO locations (name, street, category, description, latitude, longitude, photo)
            VALUES ('$name','$street','$category','$description','$latitude','$longitude','$photoName')";
    if($conn->query($sql)===TRUE) {
        echo "<script>alert('✅ New location added!'); window.location='admin.php';</script>";
        exit;
    } else {
        echo "<script>alert('❌ Error: ".$conn->error."');</script>";
    }
}

// ✅ Delete Place
if(isset($_POST['delete_id'])) {
    $id = intval($_POST['delete_id']);
    $photo_sql = "SELECT photo FROM locations WHERE id=$id";
    $photo_res = $conn->query($photo_sql);
    if($photo_res && $photo_res->num_rows>0){
        $row = $photo_res->fetch_assoc();
        if($row['photo'] && file_exists("uploads/".$row['photo'])) unlink("uploads/".$row['photo']);
    }
    $conn->query("DELETE FROM locations WHERE id=$id");
    echo "<script>alert('🗑 Place removed!'); window.location='admin.php';</script>";
    exit;
}

// ✅ Load Locations (based solely on active Business Accounts from admonBusOverview)
$locations = [];
// Fetch active business owner locations (only those with valid coordinates) and representative info
$bus_sql = "
  SELECT 
    a.id,
    a.business_name AS name,
    a.business_address AS street,
  a.business_type AS category,
  a.business_description AS description,
  a.business_contact AS contact,
    a.latitude,
    a.longitude,
    (
      SELECT bp.photo_path 
      FROM business_photos bp 
      WHERE bp.business_account_id = a.id 
      ORDER BY bp.photo_order ASC 
      LIMIT 1
    ) AS photo,
    a.created_at,
    r.first_name,
    r.last_name
  FROM business_accounts a
  LEFT JOIN business_representatives r ON a.id = r.business_account_id
  WHERE a.is_verified = 1 
    AND a.latitude IS NOT NULL AND a.longitude IS NOT NULL
  ORDER BY a.created_at DESC
";
$bus_result = $conn->query($bus_sql);
if ($bus_result && $bus_result->num_rows > 0) {
  while ($row = $bus_result->fetch_assoc()) {
    // Mark as business owner location (optional: add a flag)
    $row['is_business_owner'] = true;
    $locations[] = $row;
  }
}

// Attach up to 5 photos per business to each location entry
if (!empty($locations)) {
  $ids = array_map(function($r){ return (int)$r['id']; }, $locations);
  $ids = array_values(array_unique(array_filter($ids, fn($v) => $v > 0)));
  if (!empty($ids)) {
    $in = implode(',', $ids);
    $photosSql = "SELECT business_account_id AS id, photo_path, photo_order
            FROM business_photos
            WHERE business_account_id IN ($in)
            ORDER BY business_account_id, photo_order ASC";
    if ($photosRes = $conn->query($photosSql)) {
      $photosMap = [];
      while ($p = $photosRes->fetch_assoc()) {
        $pid = (int)$p['id'];
        if (!isset($photosMap[$pid])) $photosMap[$pid] = [];
        if (count($photosMap[$pid]) < 5) {
          $photosMap[$pid][] = $p['photo_path'];
        }
      }
      // merge back into $locations; prefer first photo as 'photo' if missing
      foreach ($locations as &$loc) {
        $lid = (int)$loc['id'];
        $loc['photos'] = isset($photosMap[$lid]) ? $photosMap[$lid] : [];
        if ((empty($loc['photo']) || $loc['photo'] === null) && !empty($loc['photos'])) {
          $loc['photo'] = $loc['photos'][0];
        }
      }
      unset($loc);
    }
  }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Admin Panel - Travel Map</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <!-- Leaflet CSS -->
    <link rel="stylesheet" href="https://unpkg.com/leaflet/dist/leaflet.css" />
    <!-- Add consistent font across the app -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <!-- Add: Poppins font -->
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;600;700;800;900&display=swap" rel="stylesheet">

    <style>
        /* Design palette */
        :root {
            --bg: #e7f5df;
            --panel: #e6e6e6;
            --input: #cfcfcf;
            --green: #36a241;
            --green-dark: #2a7d34;
            --shadow: 0 10px 18px rgba(0,0,0,0.12);
            --inset: inset 2px 2px 5px rgba(255,255,255,0.6);
            /* spacing and rounding */
            --radius-md: 14px;
            --radius-lg: 18px;
            --h-sm: 36px;
            --h-md: 44px;

            /* brand colors (already defined above; re-assert for consistency) */
            --brand: #4B5E3A;
            --brand-600: #4B5E3A;
            --brand-700: #3F4F31;
            --brand-800: #323F27;
            --brand-100: #E7EDE0;
        }

        /* Page background */
        body { background: var(--bg); }

        /* Panels */
        .panel,
        .add-panel {
            background: var(--panel);
            border-radius: 70px;
            border: none;
            box-shadow: var(--shadow);
        }

        /* Hero container */
        .hero-wrap {
            background: transparent;
            box-shadow: none;
            padding: 0;
        }
        .hero-map {
            border-radius: 70px;
            box-shadow: var(--shadow);
        }

        /* Embossed headings (MATCH screenshot style) */
        .title-emboss {
            font-weight: 900;
            text-transform: uppercase;
            letter-spacing: 1px;
            color: #1d1d1d;
            text-shadow: 0 2px 0 rgba(0,0,0,0.25);
        }

        /* Global font + text color */
        body {
            font-family: 'Montserrat', 'Segoe UI', Roboto, Arial, sans-serif !important;
            color: #1f2f1f;
        }

        /* Inputs/selects/textarea */
        input.search-input,
        input#searchStreetBox,
        #searchBox,
        input[type="text"],
        textarea,
        select {
            background: var(--input);
            border: none;
            border-radius: 16px;
            padding: 12px 14px;
            color: #2b2b2b;
            box-shadow: var(--inset);
            font-weight: 700;
        }
        input::placeholder,
        textarea::placeholder {
            text-transform: uppercase;
            color: #666;
            font-weight: 800;
            letter-spacing: .4px;
        }

        /* Category select as green pill */
        #categoryFilter {
            appearance: none;
            -webkit-appearance: none;
            -moz-appearance: none;
            background: var(--green);
            color: #fff;
            padding-right: 42px;
            position: relative;
            box-shadow: 0 6px 14px rgba(54,162,65,0.25);
            background-image:
              linear-gradient(45deg, transparent 50%, #fff 50%),
              linear-gradient(135deg, #fff 50%, transparent 50%);
            background-position:
              calc(100% - 22px) calc(50% - 3px),
              calc(100% - 16px) calc(50% - 3px);
            background-size: 6px 6px, 6px 6px;
            background-repeat: no-repeat;
        }

        /* Buttons */
        button.green-btn,
        .save-btn {
            background: var(--green);
            color: #fff;
            border: none;
            border-radius: 22px;
            padding: 12px 18px;
            font-weight: 900;
            letter-spacing: .4px;
            box-shadow: 0 8px 18px rgba(54,162,65,0.25);
        }
        button.green-btn.small { padding: 10px 14px; border-radius: 18px; }
        button.green-btn:hover,
        .save-btn:hover { background: var(--green-dark); }

        /* File input button as green pill */
        input[type="file"]::file-selector-button {
            background: var(--green);
            color: #fff;
            border: none;
            border-radius: 22px;
            padding: 10px 16px;
            margin-right: 12px;
            font-weight: 900;
            cursor: pointer;
            box-shadow: 0 8px 18px rgba(54,162,65,0.25);
        }
        input[type="file"]::-webkit-file-upload-button { /* Safari/Chrome */
            background: var(--green);
            color: #fff;
            border: none;
            border-radius: 22px;
            padding: 10px 16px;
            margin-right: 12px;
            font-weight: 900;
            cursor: pointer;
            box-shadow: 0 8px 18px rgba(54,162,65,0.25);
        }

        /* Place information box */
        .place-info-box {
            min-height: 220px;
            background: var(--input);
            border-radius: 22px;
            padding: 16px;
            color: #2b2b2b;
            box-shadow: var(--inset);
        }

    /* Body and General Styles */
  :root { --sidebar-w: 260px; }
  body { font-family: Arial, sans-serif; margin: 0; padding: 0; background: #f9f9f9; padding-left: var(--sidebar-w); }
        header { background: #2c3e50; color: white; padding: 15px; text-align: center; }
        h1 { margin: 0; font-size: 22px; }

    /* Left Sidebar */
    .sidebar {
      position: fixed;
      top: 0; left: 0;
      width: var(--sidebar-w);
      height: 100vh;
      background: var(--brand-800);
      color: #fff;
      display: flex;
      flex-direction: column;
      gap: 12px;
      padding: 14px 14px;
      box-shadow: inset 0 0 0 1px rgba(255,255,255,0.06), 4px 0 18px rgba(0,0,0,0.18);
      z-index: 900;
    }
    .sb-header { display: flex; align-items: center; gap: 10px; padding: 6px 4px 8px; }
  .sb-logo { width: 38px; height: 38px; border-radius: 50%; background: var(--brand-700); display: grid; place-items: center; overflow: hidden; border: 1px solid rgba(255,255,255,0.18); box-shadow: 0 2px 8px rgba(0,0,0,0.25) inset; }
  .sb-logo img { width: 100%; height: 100%; object-fit: cover; display: block; border-radius: 50%; }
    .sb-title { font-weight: 900; letter-spacing: .4px; font-size: 18px; }
    .sb-divider { height: 1px; background: rgba(255,255,255,0.22); margin: 10px 2px; }
    .sb-nav { display: flex; flex-direction: column; gap: 4px; }
    .sb-section-title { text-transform: none; font-weight: 800; font-size: 13px; color: #e8efe4; opacity: .9; padding: 8px 6px; }
    .sb-list { display: flex; flex-direction: column; gap: 2px; }
    .sb-item { display: flex; align-items: center; gap: 10px; color: #f3f6f0; text-decoration: none; padding: 10px 10px; border-radius: 10px; font-weight: 700; }
    .sb-item:hover { background: rgba(255,255,255,0.08); }
    .sb-item.active { background: rgba(255,255,255,0.14); }
    .sb-icon { width: 18px; height: 18px; display: inline-flex; align-items: center; justify-content: center; opacity: .95; }
    .sb-footer { margin-top: auto; }

    /* Responsive: hide sidebar on small screens */
    @media (max-width: 900px) {
      body { padding-left: 0; }
      .sidebar { display: none; }
    }

        /* -------------------
           Replace layout styles
           ------------------- */

        /* Hero map (rounded card at top) */
        .hero-wrap {
            max-width: 1000px;
            margin: 28px auto 18px;
            border-radius: 22px;
            overflow: hidden;
            box-shadow: 0 18px 40px rgba(30,80,30,0.08);
            background: linear-gradient(180deg, rgba(255,255,255,0.6), rgba(255,255,255,0.85));
            padding: 18px;
        }
        .hero-map {
            width: 100%;
            height: 360px;
            border-radius: 16px;
            overflow: hidden;
        }
        /* Controls area below hero map */
        .controls {
            max-width: 1000px;
            margin: 18px auto 48px;
            display: grid;
            grid-template-columns: 1fr 420px;
            gap: 18px;
            align-items: start;
        }

        /* Left panel (map controls + place info) */
        .controls-left {
            display: grid;
            grid-template-rows: auto 1fr;
            gap: 18px;
            height: 100%;
        }

        .panel {
            background: #e9f3e9;
            padding: 16px;
            border-radius: 12px;
            box-shadow: 0 6px 18px rgba(20,60,20,0.04);
            border: 1px solid rgba(0,0,0,0.04);
        }

        .controls-bar {
            display: grid;
            grid-template-columns: 1fr 160px;
            gap: 12px;
            align-items: center;
        }

        .controls-row {
            display: flex;
            gap: 10px;
            margin-bottom: 10px;
            align-items: center;
        }

        .label-small {
            font-size: 11px;
            text-transform: uppercase;
            color: #2b5a2b;
            font-weight: 700;
            letter-spacing: .6px;
            margin-bottom: 6px;
        }

        input.search-input, input#searchStreetBox, #searchBox, input[type="text"], textarea, select {
            background: #dcdcdc;
            border: none;
            padding: 10px 12px;
            border-radius: 8px;
            color: #222;
            width: 100%;
            box-sizing: border-box;
            outline: none;
        }

        button.green-btn {
            background: #28a745;
            color: #fff;
            border: none;
            padding: 10px 14px;
            border-radius: 18px;
            cursor: pointer;
            font-weight: 700;
            box-shadow: 0 4px 12px rgba(34,139,34,0.18);
        }
        button.green-btn.small {
            padding: 8px 10px;
            border-radius: 14px;
            font-size: 13px;
        }

        /* Place information box (large grey area) */
        .place-info-box {
            min-height: 140px;
            background: #d8d8d8;
            border-radius: 10px;
            padding: 12px;
            color: #333;
        }

        /* Right panel (add new place) */
        .add-panel {
            background: #f0f0f0;
            padding: 18px;
            border-radius: 12px;
            border: 1px solid rgba(0,0,0,0.03);
        }
        .add-panel h3 {
            margin: 0 0 12px;
            font-size: 16px;
            color: #2c5a2c;
            letter-spacing: .4px;
        }
        .field {
            margin-bottom: 10px;
        }
        .file-row {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .save-btn {
            background: #2b8f2b;
            color: #fff;
            padding: 10px 14px;
            border-radius: 12px;
            border: none;
            cursor: pointer;
            font-weight: 700;
            width: 100%;
        }

        /* Map and Places List */
        #map { width: 100%; height: 100%; }
        .places { /* ...existing code kept but ensure spacing below controls */ margin-top: 24px; }

        /* ---------- Card / grid adjustments for proportional cards ---------- */
        .card {
            background: #fff;
            border-radius: 16px;
            box-shadow: 0 6px 18px rgba(19,50,19,0.06);
            overflow: hidden;
            position: relative;
            border: 1px solid rgba(0,0,0,0.04);
            transition: transform 0.18s;
            display: flex;
            flex-direction: column;
            height: 320px;          /* fixed card height */
            min-height: 320px;
            max-height: 320px;
            box-sizing: border-box; /* include padding in height */
        }
        .card:hover { transform: translateY(-6px); }

        .card-visual {
            flex: 0 0 160px;       /* fixed image block */
            width: 100%;
            height: 160px;
            overflow: hidden;
            position: relative;
        }
    .card-visual img {
      width: 100%;
      height: 100%;
      object-fit: cover;
      display: block;
      background: #eee;
      position: relative;        /* ensure overlay can sit above */
      z-index: 1;
    }

        /* heart badge (inside visual) */
    .favorite-icon {
            position: absolute;
            top: 12px;
            right: 12px;
      width: 44px;
      height: 44px;
            border-radius: 50%;
            background: rgba(255,255,255,0.98);
            display: flex;
            align-items: center;
            justify-content: center;
            box-shadow: 0 6px 14px rgba(0,0,0,0.08);
      font-size: 24px;
      color: #b0b5ad;
            border: none;
            cursor: pointer;
            z-index: 3;
        }
    .favorite-icon:is(:hover,:focus){ transform: translateY(-1px); box-shadow: 0 8px 18px rgba(0,0,0,0.14); }
    .favorite-icon:focus{ outline: none }
    .favorite-icon:focus-visible{ outline: 2px solid #cbd5e1; outline-offset: 2px }
  .favorite-icon.is-fav{ color: #B88900; background: #fff; }
  .favorite-icon.is-fav:hover{ color: #9A7300; }
  .favorite-icon.is-fav:active{ color: #6D5200; }

       
        .card-content {
            padding: 12px 14px;
            display: flex;
            flex-direction: column;
            gap: 6px;
            flex: 1 1 auto;        
            min-height: 0;        
            box-sizing: border-box;
            overflow: hidden;
        }
    /* Title: clamp on-demand to 2 lines (no reserved height) */
    .card-content h3 {
      margin: 0;
      font-size: 16px;
      line-height: 1.2;
      font-weight: 800;
      color: #1f2f1f;
      display: -webkit-box;
      -webkit-line-clamp: 2;
      line-clamp: 2;
      -webkit-box-orient: vertical;
      overflow: hidden;
      text-overflow: ellipsis;
    }
        /* Address: single-line ellipsis */
        .card-content .address {
            margin: 0;
            font-size: 13px;
            color: #6a6f67;
      white-space: nowrap !important;
            overflow: hidden;
            text-overflow: ellipsis;
      line-height: 1.35;
      min-height: 1.35em; /* reserve exactly one line */
        }
        /* Category: single-line ellipsis */
        .card-content .category {
            margin: 0;
            font-size: 12px;
            color: #8aa07a;
            font-weight: 700;
            letter-spacing: 0.4px;
      white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
      line-height: 1.35;
      min-height: 1.35em; /* reserve exactly one line */
        }

        /* spacer keeps the button anchored to bottom */
        .card-content .spacer { flex: 1 1 auto; min-height: 6px; }

        .see-more-btn {
            display: inline-block;
            align-self: center;
            padding: 6px 18px;
            background: #2f5f2f;
            color: #fff;
            border-radius: 12px;
            border: none;
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
            box-shadow: 0 6px 14px rgba(47,95,47,0.12);
            margin-top: 8px;
            flex-shrink: 0;
        }
        .see-more-btn:hover { background: #254b25; }

        /* ensure grid spacing looks like design */
        .places {
            display: grid;
            grid-template-columns: repeat(7, minmax(0, 1fr)); /* 7 cards per row */
            gap: 18px;
            margin: 24px auto;
            max-width: 1820px; /* widen container to fit 7 columns nicely */
            padding: 0 12px;
            box-sizing: border-box;
        }
 
        /* responsive breakpoints */
        @media (max-width: 1500px) {
            .places { grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 16px; }
        }
        @media (max-width: 1200px) {
            .places { grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 14px; }
        }
        @media (max-width: 900px) {
            .places { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
        }
        @media (max-width: 520px) {
            .places { grid-template-columns: 1fr; gap: 10px; }
        }

        /* --- Modal Design to match screenshot --- */
        .modal {
            display: none;
            position: fixed;
            z-index: 9999;
            left: 0; top: 0; width: 100vw; height: 100vh;
            background: rgba(30,40,50,0.55);
            backdrop-filter: blur(6px);
            -webkit-backdrop-filter: blur(6px);
            transition: background 0.2s;
            overflow-y: auto;
        }
        .modal-content {
            width: 520px;
            max-width: 96vw;
            margin: 40px auto;
            background: #fff;
            border-radius: 28px;
            overflow: hidden;
            box-shadow: 0 24px 64px rgba(30,40,60,0.22);
            position: relative;
            font-family: 'Montserrat', 'Segoe UI', Roboto, Arial, sans-serif;
            padding: 0;
            animation: modalPop 0.22s cubic-bezier(.5,1.5,.5,1);
        }
        @keyframes modalPop {
            0% { transform: scale(.92); opacity: 0; }
            100% { transform: scale(1); opacity: 1; }
        }
        .modal-hero {
            position: relative;
            width: 100%;
            height: 340px; /* increased from 220px */
            background: #f4f4f4;
            overflow: hidden;
        }
        .modal-hero img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            display: block;
        }
        .modal-badge {
            position: absolute;
            left: 18px;
            top: 18px;
            background: #ffe07a;
            color: #222;
            padding: 8px 22px;
            border-radius: 10px;
            font-weight: 700;
            font-size: 15px;
            box-shadow: 0 6px 18px rgba(10,30,10,0.08);
            letter-spacing: 0.5px;
            font-family: inherit;
        }
        .close-modal {
            position: absolute;
            right: 18px;
            top: 18px;
            width: 38px;
            height: 38px;
            border-radius: 50%;
            background: rgba(255,255,255,0.98);
            border: none;
            font-size: 22px;
            line-height: 1;
            cursor: pointer;
            box-shadow: 0 6px 18px rgba(0,0,0,0.10);
            display: flex;
            align-items: center;
            justify-content: center;
            transition: background 0.18s;
        }
        .close-modal:hover {
            background: #e74c3c;
            color: #fff;
        }
        .modal-body {
            padding: 32px 32px 24px 32px;
        }
        .modal-title {
            margin: 0 0 10px 0;
            font-size: 2.2rem;
            font-weight: 800;
            color: #222;
            font-family: 'Montserrat', 'Segoe UI', Arial, sans-serif;
            line-height: 1.1;
        }
        .modal-info-row {
            margin-bottom: 10px;
            font-size: 16px;
            color: #444;
            font-family: inherit;
        }
        .modal-info-row strong {
            color: #222;
            font-weight: 700;
            font-family: inherit;
        }
        .modal-description {
            margin: 12px 0 18px 0;
            color: #484c45;
            font-size: 16px;
            line-height: 1.55;
            font-family: inherit;
        }
        .modal-actions {
            display: flex;
            gap: 14px;
            justify-content: flex-start;
            margin-top: 18px;
        }
        .modal-delete {
            background: #4b5a3a;
            color: #fff;
            border: none;
            padding: 12px 28px;
            border-radius: 8px;
            cursor: pointer;
            font-weight: 700;
            font-size: 16px;
            transition: background 0.18s;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .modal-delete:hover {
            background: #2f3a1f;
        }
        @media (max-width: 600px) {
            .modal-content { width: 98vw; margin: 10px auto; }
            .modal-hero { height: 120px; }
            .modal-body { padding: 16px 10px 12px 10px; }
            .modal-title { font-size: 1.2rem; }
        }

        /* === Green palette (Tailwind-like) === */
:root {
    --g50:  #f0fdf4;
    --g100: #dcfce7;
    --g200: #bbf7d0;
    --g300: #86efac;
    --g400: #4ade80;
    --g500: #22c55e;
    --g600: #16a34a;
    --g700: #15803d;
    --g800: #166534;
    --g900: #14532d;

    --green: var(--g600);
    --green-600: var(--g600);
    --green-700: var(--g700);
    --green-800: var(--g800);
    --green-900: var(--g900);
}

/* Header */
header { background: var(--green-800) !important; }

/* Primary buttons */
button.green-btn,
.save-btn {
    background: var(--green-600) !important;
    box-shadow: 0 8px 18px rgba(21,128,61,0.25) !important;
}
button.green-btn:hover,
.save-btn:hover { background: var(--green-700) !important; }

/* Category select pill */
#categoryFilter {
    background: var(--green-600) !important;
    box-shadow: 0 6px 14px rgba(21,128,61,0.25) !important;
    color: #fff !important;
}

/* See more button */
.see-more-btn {
    background: var(--green-700) !important;
    box-shadow: 0 6px 14px rgba(21,128,61,0.20) !important;
}
.see-more-btn:hover { background: var(--green-800) !important; }

/* Place info box to light green */
.place-info-box {
    background: var(--g100) !important;
    color: var(--green-900) !important;
}

/* Modal badge and actions */
.modal-badge {
    background: var(--g100) !important;
    color: var(--green-800) !important;
}

/* Delete as green action (per provided design) */
.modal-delete {
    background: var(--green-700) !important;
    color: #fff !important;
    box-shadow: 0 8px 18px rgba(21,128,61,0.20) !important;
}
.modal-delete:hover { background: var(--green-800) !important; }

/* Close (X) hover stays greeny to match palette */
.close-modal:hover {
    background: var(--green-700) !important;
    color: #fff !important;
}

/* === Brand color (from image) overrides === */
:root{
  --brand: #4B5E3A;       /* main */
  --brand-600: #4B5E3A;   /* base */
  --brand-700: #3F4F31;   /* darker hover */
  --brand-800: #323F27;   /* darkest */
  --brand-100: #E7EDE0;   /* soft tint */
}

/* Header */
header{ background: var(--brand-800) !important; }

/* Primary actions */
button.green-btn,
.save-btn{
  background: var(--brand-600) !important;
  box-shadow: 0 8px 18px rgba(50,63,39,0.25) !important;
}
button.green-btn:hover,
.save-btn:hover{ background: var(--brand-700) !important; }

/* Category select pill */
#categoryFilter{
  background: var(--brand-600) !important;
  color:#fff !important;
  box-shadow: 0 6px 14px rgba(50,63,39,0.22) !important;
}

/* See more button */
.see-more-btn{
  background: var(--brand-700) !important;
  box-shadow: 0 6px 14px rgba(50,63,39,0.20) !important;
}
.see-more-btn:hover{ background: var(--brand-800) !important; }

/* Info panel tint */
.place-info-box{
  background: var(--brand-100) !important;
  color: var(--brand-800) !important;
}

/* Modal accents */
.modal-badge{
  background: var(--brand-100) !important;
  color: var(--brand-800) !important;
}
.modal-delete{
  background: var(--brand-700) !important;
  color:#fff !important;
}
.modal-delete:hover{ background: var(--brand-800) !important; }
.close-modal:hover{
  background: var(--brand-700) !important;
  color:#fff !important;
}

/* --- Modal info colors to match brand palette --- */
.modal-info-row { 
    color: var(--brand-700) !important; /* values (address text, description text, coords) */
}
.modal-info-row strong {
    color: var(--brand-800) !important; /* labels (Address:, Description:, Latitude:, Longitude:) */
}
.modal-description {
    color: var(--brand-700) !important; /* paragraph description */
}

/* File input button: match brand swatch color */
input[type="file"]::file-selector-button,
input[type="file"]::-webkit-file-upload-button {
    background: var(--brand-600) !important; /* dark green from swatch */
    color: #fff !important;
    border: none !important;
    border-radius: 22px !important;
    padding: 10px 16px !important;
    font-weight: 900 !important;
    cursor: pointer !important;
    box-shadow: 0 8px 18px rgba(50,63,39,0.25) !important;
}
input[type="file"]::file-selector-button:hover,
input[type="file"]::-webkit-file-upload-button:hover {
    background: var(--brand-700) !important; /* hover shade */
}

/* === Consistent theme overrides (font, color, proportions) === */
		:root {
			/* spacing and rounding */
			--radius-md: 14px;
			--radius-lg: 18px;
			--h-sm: 36px;
			--h-md: 44px;

			/* brand colors (already defined above; re-assert for consistency) */
			--brand: #4B5E3A;
			--brand-600: #4B5E3A;
			--brand-700: #3F4F31;
			--brand-800: #323F27;
			--brand-100: #E7EDE0;
		}

		/* Panels and info box rounding consistency */
		.panel, .add-panel { border-radius: var(--radius-lg) !important; }
		.place-info-box {
			border-radius: var(--radius-lg) !important;
			background: var(--brand-100) !important;
			color: var(--brand-800) !important;
		}

		/* Headings */
		.title-emboss { color: var(--brand-800) !important; }

		/* Inputs/selects/textarea proportional height + weight */
		input.search-input, input#searchStreetBox, #searchBox,
		input[type="text"], select, textarea {
			border-radius: var(--radius-md) !important;
			height: var(--h-md) !important;
			font-weight: 700 !important;
		}
		textarea { min-height: 110px !important; height: auto !important; }

		/* Category select pill and its proportions */
		#categoryFilter {
			min-height: var(--h-md) !important;
			border-radius: var(--radius-md) !important;
			font-weight: 800 !important;
			letter-spacing: .4px !important;
		}

		/* Primary buttons (Reset/Search/Save) */
		button.green-btn, .save-btn {
			min-height: var(--h-md) !important;
			border-radius: 22px !important;
			background: var(--brand-600) !important;
		}
		button.green-btn.small { min-height: var(--h-sm) !important; border-radius: var(--radius-md) !important; }
		button.green-btn:hover, .save-btn:hover { background: var(--brand-700) !important; }

		/* File input button consistent with brand */
		input[type="file"]::file-selector-button,
		input[type="file"]::-webkit-file-upload-button {
			min-height: var(--h-sm) !important;
			border-radius: 22px !important;
			background: var(--brand-600) !important;
			color: #fff !important;
		}
		input[type="file"]::file-selector-button:hover,
		input[type="file"]::-webkit-file-upload-button:hover {
			background: var(--brand-700) !important;
		}

		/* Card action button */
		.see-more-btn {
			min-height: var(--h-sm) !important;
			border-radius: var(--radius-md) !important;
			background: var(--brand-700) !important;
		}
		.see-more-btn:hover { background: var(--brand-800) !important; }

		/* Modal typography and colors */
		.modal-title { font-family: 'Montserrat', 'Segoe UI', Arial, sans-serif !important; }
		.modal-badge { background: var(--brand-100) !important; color: var(--brand-800) !important; }
		.modal-info-row { color: var(--brand-700) !important; }
		.modal-info-row strong { color: var(--brand-800) !important; }
		.modal-description { color: var(--brand-700) !important; }
		.modal-delete { background: var(--brand-700) !important; }
		.modal-delete:hover { background: var(--brand-800) !important; }
		.close-modal:hover { background: var(--brand-700) !important; color: #fff !important; }

        /* Brand font switch */
        :root {
		--font-brand: 'Poppins', 'Montserrat', 'Segoe UI', Roboto, Arial, sans-serif;
	}

		/* Apply globally */
		body,
		.title-emboss,
		.modal-title,
		.card-content h3,
		button,
		input,
		select,
		textarea,
		.label-small,
		header h1 {
			font-family: var(--font-brand) !important;
		}

		/* Headings weight and spacing to match sample */
		.title-emboss,
		.modal-title,
		.card-content h3 {
			font-weight: 800 !important;
			letter-spacing: 0 !important;
		}

		/* Ensure inputs/buttons inherit font consistently */
		input, select, textarea, button {
			font-weight: 600 !important;
		}

		/* Modal title larger, crisp */
		.modal-title {
			font-size: 2rem !important;
		}

		/* Page title a bit bolder */
		header h1 { font-weight: 800 !important; }

		/* Card title balance */
		.card-content h3 { font-size: 1rem !important; }

		/* Optional: improve text rendering */
		html, body { -webkit-font-smoothing: antialiased; -moz-osx-font-smoothing: grayscale; }

        /* Right panel = same look as left panel */
.add-panel {
    background: #e9f3e9 !important;             /* match left .panel */
    padding: 16px !important;
    border-radius: 12px !important;
    border: 1px solid rgba(0,0,0,0.04) !important;
    box-shadow: 0 6px 18px rgba(20,60,20,0.04) !important;
}

/* Title style stays embossed */
.add-panel .title-emboss { color: #1d1d1d !important; }

/* Inputs/select/textarea on the right: same pill format as left */
.add-panel .field > input[type="text"],
.add-panel .field > select,
.add-panel .field > textarea {
    background: var(--input) !important;
    color: #2b2b2b !important;
    border: none !important;
    border-radius: 26px !important;
    padding: 0 18px !important;
    height: 52px !important;                     /* proportional height */
    box-shadow: var(--inset) !important;
    font-weight: 800 !important;
    letter-spacing: .4px !important;
}
.add-panel .field > textarea {
    height: 140px !important;                    /* proportional to other pills */
    padding: 14px 18px !important;
    resize: vertical;
}
.add-panel .field > input::placeholder,
.add-panel .field > textarea::placeholder {
    text-transform: uppercase !important;
    color: #666 !important;
    font-weight: 800 !important;
    letter-spacing: .4px !important;
}

/* File input button on the right matches pill/button format */
.add-panel input[type="file"]::file-selector-button,
.add-panel input[type="file"]::-webkit-file-upload-button {
    height: 48px !important;
    border-radius: 26px !important;
    padding: 0 16px !important;
    font-weight: 900 !important;
    letter-spacing: .4px !important;
    box-shadow: 0 8px 18px rgba(0,0,0,0.12) !important;
}

/* Save button: same pill, shadow, and proportion as left action buttons */
.add-panel .save-btn {
    height: 52px !important;
    border-radius: 28px !important;
    font-weight: 900 !important;
    letter-spacing: .6px !important;
    text-transform: uppercase !important;
    box-shadow: 0 8px 18px rgba(0,0,0,0.18) !important;
    width: 100% !important;
}

/* Spacing between fields for visual rhythm */
.add-panel .field { margin-bottom: 12px !important; }

/* Equal-height columns + fill left bottom panel to align bottoms */
.controls {
	/* make both grid items share the same track height */
	align-items: stretch !important;
}
.controls-left {
	/* two rows: top auto, bottom fills remaining space */
	display: grid !important;
	grid-template-rows: auto 1fr !important;
	height: 100% !important;
}
/* make the second (PLACE INFORMATION) panel fill the left column height */
.controls-left > .panel:last-child {
	height: 100% !important;
	display: flex !important;
	flex-direction: column !important;
}
/* let content inside grow so bottom edge aligns perfectly */
.controls-left > .panel:last-child .place-info-box {
	flex: 1 1 auto !important;
}

/* ensure the right column panel stretches to the same height */
.add-panel {
	align-self: stretch !important;
	height: 100% !important;
	display: flex !important;
	flex-direction: column !important;
}

/* Smaller, consistent control heights */
:root {
  --h-sm: 34px !important;
  --h-md: 40px !important;
}

/* Left controls (already use variables) – no change needed */

/* Right panel: replace fixed heights with smaller variables */
.add-panel .field > input[type="text"],
.add-panel .field > select {
  height: var(--h-md) !important;
  border-radius: 22px !important; /* tighten radius for smaller height */
  padding: 0 14px !important;
}
.add-panel .field > textarea {
  min-height: 100px !important;   /* was 140px */
  height: auto !important;
  border-radius: 18px !important;
  padding: 10px 14px !important;
}

/* Buttons */
button.green-btn.small {
  min-height: var(--h-sm) !important;
  padding: 0 12px !important;
}
button.green-btn,
.save-btn {
  min-height: var(--h-md) !important;
  padding: 0 16px !important;
}
.add-panel .save-btn {
  height: var(--h-md) !important;  /* override previous fixed 52px */
  border-radius: 22px !important;
}

/* File input button */
input[type="file"]::file-selector-button,
input[type="file"]::-webkit-file-upload-button,
.add-panel input[type="file"]::file-selector-button,
.add-panel input[type="file"]::-webkit-file-upload-button {
  height: var(--h-sm) !important;
  padding: 0 12px !important;
  border-radius: 20px !important;
}

/* Category pill */
#categoryFilter {
  min-height: var(--h-md) !important;
  border-radius: 20px !important;
  padding-right: 38px !important;
}

/* Slightly smaller controls (final tweak) */
:root {
  --h-sm: 30px !important;  /* was 34px */
  --h-md: 36px !important;  /* was 40px */
}

/* Right panel inputs/selects */
.add-panel .field > input[type="text"],
.add-panel .field > select {
  height: var(--h-md) !important;
  border-radius: 18px !important;
  padding: 0 12px !important;
}
.add-panel .field > textarea {
  min-height: 84px !important;     /* was 100px */
  height: auto !important;
  border-radius: 14px !important;
  padding: 8px 12px !important;
}

/* Buttons (left and right) */
button.green-btn.small {
  min-height: var(--h-sm) !important;
  padding: 0 10px !important;
}
button.green-btn,
.save-btn {
  min-height: var(--h-md) !important;
  padding: 0 14px !important;
}
.add-panel .save-btn {
  height: var(--h-md) !important;
  border-radius: 18px !important;
}

/* File selector button */
input[type="file"]::file-selector-button,
input[type="file"]::-webkit-file-upload-button,
.add-panel input[type="file"]::file-selector-button,
.add-panel input[type="file"]::-webkit-file-upload-button {
  height: var(--h-sm) !important;
  padding: 0 10px !important;
  border-radius: 16px !important;
}

/* Category select pill */
#categoryFilter {
  min-height: var(--h-md) !important;
  border-radius: 18px !important;
  padding-right: 34px !important;
}

/* FINAL compact sizing */
:root {
  --h-sm: 26px !important;  /* smaller small buttons/controls */
  --h-md: 32px !important;  /* smaller regular controls */
}

/* Panels and spacing */
.panel,
.add-panel { padding: 12px !important; }
.controls { gap: 12px !important; }
.label-small { margin-bottom: 4px !important; }
.add-panel .field { margin-bottom: 8px !important; }

/* Stop forcing equal-height columns so overall height shrinks */
.controls-left {
  grid-template-rows: auto auto !important;
  height: auto !important;
}
.controls-left > .panel:last-child {
  height: auto !important;
}
.add-panel {
  align-self: start !important;
  height: auto !important;
}

/* Inputs/selects/textarea smaller pills */
.add-panel .field > input[type="text"],
.add-panel .field > select,
input.search-input,
#searchBox,
#searchStreetBox,
select#categoryFilter {
  height: var(--h-md) !important;
  border-radius: 14px !important;
  padding: 0 10px !important;
}
.add-panel .field > textarea {
  min-height: 72px !important;
  border-radius: 12px !important;
  padding: 8px 10px !important;
}

/* Buttons smaller */
button.green-btn.small {
  min-height: var(--h-sm) !important;
  padding: 0 10px !important;
  border-radius: 12px !important;
}
button.green-btn,
.save-btn {
  min-height: var(--h-md) !important;
  padding: 0 12px !important;
  border-radius: 16px !important;
}

/* File selector button smaller */
input[type="file"]::file-selector-button,
input[type="file"]::-webkit-file-upload-button {
  height: var(--h-sm) !important;
  padding: 0 8px !important;
  border-radius: 14px !important;
}

/* Category pill */
#categoryFilter {
  min-height: var(--h-md) !important;
  border-radius: 14px !important;
  padding-right: 30px !important;
}

/* Place info panel smaller */
.place-info-box {
  min-height: 96px !important;
  padding: 12px !important;
}

/* Prevent any cutting inside cards */
.card {
  height: auto !important;       /* allow content to define height */
  max-height: none !important;   /* remove hard cap */
  overflow: visible !important;  /* do not clip bottom text */
}

/* Extra breathing room at the bottom of text/content */
.card-content { padding-bottom: 16px !important; }

/* Ensure text rows are aligned: address = 2 lines, category = 1 line */
.card-content .address {
  white-space: normal !important;
  overflow: hidden !important;
  text-overflow: ellipsis !important;
  display: -webkit-box !important;
  line-clamp: 2 !important;
  -webkit-line-clamp: 2 !important;
  -webkit-box-orient: vertical !important;
  line-height: 1.35 !important;
  /* no reserved height: expands to 2 lines only when needed */
}
.card-content .category {
  white-space: nowrap !important;
  overflow: hidden !important;
  text-overflow: ellipsis !important;
  line-height: 1.35 !important;
  min-height: 1.35em !important; /* reserve exactly one line */
}

/* Square-ish cards */
.card {
  border-radius: 8px !important;      /* was 16px */
}
.card-visual {
  border-top-left-radius: 8px !important;
  border-top-right-radius: 8px !important;
  /* keep overflow hidden so the image corners follow the card */
  overflow: hidden !important;
}

/* ===== List of Locations header + sorting (green palette) ===== */
.locations-section {
  max-width: 1200px;
  margin: 28px auto 0;
  padding: 0 12px;
}
.locs-header {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-bottom: 12px;
}
.locs-pin {
  font-size: 28px;
  line-height: 1;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 32px;
  height: 32px;
}
.locs-pin svg { width: 28px; height: 28px; display: block; filter: drop-shadow(0 2px 2px rgba(0,0,0,0.18)); }
.locs-title {
  margin: 0;
  text-transform: uppercase;
  font-weight: 900;
  letter-spacing: 1px;
  color: #111;
  text-shadow: 0 4px 0 rgba(0,0,0,0.25);
  font-family: var(--font-brand, 'Poppins', 'Montserrat', 'Segoe UI', Arial, sans-serif);
}

/* Sorting area */
.sorting-bar.fancy-sort {
  display: grid;
  gap: 8px;
  margin: 10px 0 8px 0;
}
.sort-row {
  display: flex;
  align-items: center;
  gap: 12px;
}
.sort-label,
.showing-key,
.sep {
  text-transform: uppercase;
  font-weight: 800;
  letter-spacing: .6px;
  color: #111;
  text-shadow: 0 2px 0 rgba(0,0,0,0.18);
  font-family: var(--font-brand, 'Poppins', 'Montserrat', 'Segoe UI', Arial, sans-serif);
}

/* Green pill select (use brand palette) */
.sort-select {
  appearance: none;
  -webkit-appearance: none;
  -moz-appearance: none;
  background: var(--brand-600);
  color: #fff;
  border: none;
  border-radius: 16px;
  padding: 8px 40px 8px 14px;
  font-weight: 800;
  text-transform: uppercase;
  letter-spacing: .6px;
  box-shadow: 0 8px 18px rgba(50,63,39,0.20);
  cursor: pointer;
  background-image:
    linear-gradient(45deg, transparent 50%, #fff 50%),
    linear-gradient(135deg, #fff 50%, transparent 50%);
  background-position:
    calc(100% - 22px) calc(50% + 1px),
    calc(100% - 16px) calc(50% + 1px);
  background-size: 6px 6px, 6px 6px;
  background-repeat: no-repeat;
}
.sort-select:hover { background: var(--brand-700); }

.showing-row {
  display: flex;
  align-items: baseline;
  gap: 8px;
}
.showing-value {
  text-transform: uppercase;
  font-weight: 800;
  letter-spacing: .6px;
  color: #1a1a1a;
  text-shadow: 0 2px 0 rgba(0,0,0,0.18);
  font-family: var(--font-brand, 'Poppins', 'Montserrat', 'Segoe UI', Arial, sans-serif);
}

/* Card size overrides */
:root {
  --card-min: 340px;           /* target card width */
  --card-gap: 16px;            /* spacing between cards */
  --card-visual-h: 220px;      /* image block height */
}

/* Grid: make each card "this big" */
.places {
  grid-template-columns: repeat(auto-fill, minmax(var(--card-min), 1fr)) !important;
  gap: var(--card-gap) !important;
  max-width: 1200px !important;  /* align with header container */
  padding: 0 !important;
  margin: 24px auto !important;
}

/* Card: keep auto height so text never gets cut */
.card {
  width: 100% !important;
  height: auto !important;
  max-height: none !important;
}

/* Image block height for consistent look */
.card-visual {
  height: var(--card-visual-h) !important;
}

/* Responsive tweak for small screens */
@media (max-width: 600px) {
  :root { --card-min: 280px; --card-visual-h: 180px; }
  .places { grid-template-columns: 1fr !important; }
}

/* Force 4 cards per row on desktop */
.places { 
  grid-template-columns: repeat(4, minmax(0, 1fr)) !important; 
}

/* Responsive fallbacks */
@media (max-width: 1200px) {
  .places { grid-template-columns: repeat(3, minmax(0, 1fr)) !important; }
}
@media (max-width: 900px) {
  .places { grid-template-columns: repeat(2, minmax(0, 1fr)) !important; }
}
@media (max-width: 520px) {
  .places { grid-template-columns: 1fr !important; }
}

/* Sort/Filter: keep in one line and shorten the dropdown */
.sort-row { align-items: center !important; gap: 12px !important; }
.sort-label { white-space: nowrap !important; }
.sort-select {
  width: 260px !important;         /* make it short */
  flex: 0 0 260px !important;       /* prevent stretching */
}

/* Mobile fallback: allow full width and wrapping */
@media (max-width: 600px) {
  .sort-row { flex-wrap: wrap !important; }
  .sort-select { width: 100% !important; flex: 1 1 100% !important; }
}

/* --- Modal Design to match screenshot --- */
        .modal {
            display: none;
            position: fixed;
            z-index: 9999;
            left: 0; top: 0; width: 100vw; height: 100vh;
            background: rgba(30,40,50,0.55);
            backdrop-filter: blur(6px);
            -webkit-backdrop-filter: blur(6px);
            transition: background 0.2s;
            overflow-y: auto;
        }
        .modal-content {
            width: 520px;
            max-width: 96vw;
            margin: 40px auto;
            background: #fff;
            border-radius: 28px;
            overflow: hidden;
            box-shadow: 0 24px 64px rgba(30,40,60,0.22);
            position: relative;
            font-family: 'Montserrat', 'Segoe UI', Roboto, Arial, sans-serif;
            padding: 0;
            animation: modalPop 0.22s cubic-bezier(.5,1.5,.5,1);
        }
        @keyframes modalPop {
            0% { transform: scale(.92); opacity: 0; }
            100% { transform: scale(1); opacity: 1; }
        }
        .modal-hero {
            position: relative;
            width: 100%;
            height: 340px; /* increased from 220px */
            background: #f4f4f4;
            overflow: hidden;
        }
        .modal-hero img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            display: block;
        }
        .modal-badge {
            position: absolute;
            left: 18px;
            top: 18px;
            background: #ffe07a;
            color: #222;
            padding: 8px 22px;
            border-radius: 10px;
            font-weight: 700;
            font-size: 15px;
            box-shadow: 0 6px 18px rgba(10,30,10,0.08);
            letter-spacing: 0.5px;
            font-family: inherit;
        }
        .close-modal {
            position: absolute;
            right: 18px;
            top: 18px;
            width: 38px;
            height: 38px;
            border-radius: 50%;
            background: rgba(255,255,255,0.98);
            border: none;
            font-size: 22px;
            line-height: 1;
            cursor: pointer;
            box-shadow: 0 6px 18px rgba(0,0,0,0.10);
            display: flex;
            align-items: center;
            justify-content: center;
            transition: background 0.18s;
        }
        .close-modal:hover {
            background: #e74c3c;
            color: #fff;
        }
        .modal-body {
            padding: 32px 32px 24px 32px;
        }
        .modal-title {
            margin: 0 0 10px 0;
            font-size: 2.2rem;
            font-weight: 800;
            color: #222;
            font-family: 'Montserrat', 'Segoe UI', Arial, sans-serif;
            line-height: 1.1;
        }
        .modal-info-row {
            margin-bottom: 10px;
            font-size: 16px;
            color: #444;
            font-family: inherit;
        }
        .modal-info-row strong {
            color: #222;
            font-weight: 700;
            font-family: inherit;
        }
        .modal-description {
            margin: 12px 0 18px 0;
            color: #484c45;
            font-size: 16px;
            line-height: 1.55;
            font-family: inherit;
        }
        .modal-actions {
            display: flex;
            gap: 14px;
            justify-content: flex-start;
            margin-top: 18px;
        }
        .modal-delete {
            background: #4b5a3a;
            color: #fff;
            border: none;
            padding: 12px 28px;
            border-radius: 8px;
            cursor: pointer;
            font-weight: 700;
            font-size: 16px;
            transition: background 0.18s;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .modal-delete:hover {
            background: #2f3a1f;
        }
        @media (max-width: 600px) {
            .modal-content { width: 98vw; margin: 10px auto; }
            .modal-hero { height: 120px; }
            .modal-body { padding: 16px 10px 12px 10px; }
            .modal-title { font-size: 1.2rem; }
        }

        /* === Green palette (Tailwind-like) === */
:root {
    --g50:  #f0fdf4;
    --g100: #dcfce7;
    --g200: #bbf7d0;
    --g300: #86efac;
    --g400: #4ade80;
    --g500: #22c55e;
    --g600: #16a34a;
    --g700: #15803d;
    --g800: #166534;
    --g900: #14532d;

    --green: var(--g600);
    --green-600: var(--g600);
    --green-700: var(--g700);
    --green-800: var(--g800);
    --green-900: var(--g900);
}

/* Header */
header { background: var(--green-800) !important; }

/* Primary buttons */
button.green-btn,
.save-btn {
    background: var(--green-600) !important;
    box-shadow: 0 8px 18px rgba(21,128,61,0.25) !important;
}
button.green-btn:hover,
.save-btn:hover { background: var(--green-700) !important; }

/* Category select pill */
#categoryFilter {
    background: var(--green-600) !important;
    box-shadow: 0 6px 14px rgba(21,128,61,0.25) !important;
    color: #fff !important;
}

/* See more button */
.see-more-btn {
    background: var(--green-700) !important;
    box-shadow: 0 6px 14px rgba(21,128,61,0.20) !important;
}
.see-more-btn:hover { background: var(--green-800) !important; }

/* Place info box to light green */
.place-info-box {
    background: var(--g100) !important;
    color: var(--green-900) !important;
}

/* Modal badge and actions */
.modal-badge {
    background: var(--g100) !important;
    color: var(--green-800) !important;
}

/* Delete as green action (per provided design) */
.modal-delete {
    background: var(--green-700) !important;
    color: #fff !important;
    box-shadow: 0 8px 18px rgba(21,128,61,0.20) !important;
}
.modal-delete:hover { background: var(--green-800) !important; }

/* Close (X) hover stays greeny to match palette */
.close-modal:hover {
    background: var(--green-700) !important;
    color: #fff !important;
}

/* === Brand color (from image) overrides === */
:root{
  --brand: #4B5E3A;       /* main */
  --brand-600: #4B5E3A;   /* base */
  --brand-700: #3F4F31;   /* darker hover */
  --brand-800: #323F27;   /* darkest */
  --brand-100: #E7EDE0;   /* soft tint */
}

/* Header */
header{ background: var(--brand-800) !important; }

/* Primary actions */
button.green-btn,
.save-btn{
  background: var(--brand-600) !important;
  box-shadow: 0 8px 18px rgba(50,63,39,0.25) !important;
}
button.green-btn:hover,
.save-btn:hover{ background: var(--brand-700) !important; }

/* Category select pill */
#categoryFilter{
  background: var(--brand-600) !important;
  color:#fff !important;
  box-shadow: 0 6px 14px rgba(50,63,39,0.22) !important;
}

/* See more button */
.see-more-btn{
  background: var(--brand-700) !important;
  box-shadow: 0 6px 14px rgba(50,63,39,0.20) !important;
}
.see-more-btn:hover{ background: var(--brand-800) !important; }

/* Info panel tint */
.place-info-box{
  background: var(--brand-100) !important;
  color: var(--brand-800) !important;
}

/* Modal accents */
.modal-badge{
  background: var(--brand-100) !important;
  color: var(--brand-800) !important;
}
.modal-delete{
  background: var(--brand-700) !important;
  color:#fff !important;
}
.modal-delete:hover{ background: var(--brand-800) !important; }
.close-modal:hover{
  background: var(--brand-700) !important;
  color:#fff !important;
}

/* --- Modal info colors to match brand palette --- */
.modal-info-row { 
    color: var(--brand-700) !important; /* values (address text, description text, coords) */
}
.modal-info-row strong {
    color: var(--brand-800) !important; /* labels (Address:, Description:, Latitude:, Longitude:) */
}
.modal-description {
    color: var(--brand-700) !important; /* paragraph description */
}

/* File input button: match brand swatch color */
input[type="file"]::file-selector-button,
input[type="file"]::-webkit-file-upload-button {
    background: var(--brand-600) !important; /* dark green from swatch */
    color: #fff !important;
    border: none !important;
    border-radius: 22px !important;
    padding: 10px 16px !important;
    font-weight: 900 !important;
    cursor: pointer !important;
    box-shadow: 0 8px 18px rgba(50,63,39,0.25) !important;
}
input[type="file"]::file-selector-button:hover,
input[type="file"]::-webkit-file-upload-button:hover {
    background: var(--brand-700) !important; /* hover shade */
}

/* === Consistent theme overrides (font, color, proportions) === */
		:root {
			/* spacing and rounding */
			--radius-md: 14px;
			--radius-lg: 18px;
			--h-sm: 36px;
			--h-md: 44px;

			/* brand colors (already defined above; re-assert for consistency) */
			--brand: #4B5E3A;
			--brand-600: #4B5E3A;
			--brand-700: #3F4F31;
			--brand-800: #323F27;
			--brand-100: #E7EDE0;
		}

		/* Panels and info box rounding consistency */
		.panel, .add-panel { border-radius: var(--radius-lg) !important; }
		.place-info-box {
			border-radius: var(--radius-lg) !important;
			background: var(--brand-100) !important;
			color: var(--brand-800) !important;
		}

		/* Headings */
		.title-emboss { color: var(--brand-800) !important; }

		/* Inputs/selects/textarea proportional height + weight */
		input.search-input, input#searchStreetBox, #searchBox,
		input[type="text"], select, textarea {
			border-radius: var(--radius-md) !important;
			height: var(--h-md) !important;
			font-weight: 700 !important;
		}
		textarea { min-height: 110px !important; height: auto !important; }

		/* Category select pill and its proportions */
		#categoryFilter {
			min-height: var(--h-md) !important;
			border-radius: var(--radius-md) !important;
			font-weight: 800 !important;
			letter-spacing: .4px !important;
		}

		/* Primary buttons (Reset/Search/Save) */
		button.green-btn, .save-btn {
			min-height: var(--h-md) !important;
			border-radius: 22px !important;
			background: var(--brand-600) !important;
		}
		button.green-btn.small { min-height: var(--h-sm) !important; border-radius: var(--radius-md) !important; }
		button.green-btn:hover, .save-btn:hover { background: var(--brand-700) !important; }

		/* File input button consistent with brand */
		input[type="file"]::file-selector-button,
		input[type="file"]::-webkit-file-upload-button {
			min-height: var(--h-sm) !important;
			border-radius: 22px !important;
			background: var(--brand-600) !important;
			color: #fff !important;
		}
		input[type="file"]::file-selector-button:hover,
		input[type="file"]::-webkit-file-upload-button:hover {
			background: var(--brand-700) !important;
		}

		/* Card action button */
		.see-more-btn {
			min-height: var(--h-sm) !important;
			border-radius: var(--radius-md) !important;
			background: var(--brand-700) !important;
		}
		.see-more-btn:hover { background: var(--brand-800) !important; }

		/* Modal typography and colors */
		.modal-title { font-family: 'Montserrat', 'Segoe UI', Arial, sans-serif !important; }
		.modal-badge { background: var(--brand-100) !important; color: var(--brand-800) !important; }
		.modal-info-row { color: var(--brand-700) !important; }
		.modal-info-row strong { color: var(--brand-800) !important; }
		.modal-description { color: var(--brand-700) !important; }
		.modal-delete { background: var(--brand-700) !important; }
		.modal-delete:hover { background: var(--brand-800) !important; }
		.close-modal:hover { background: var(--brand-700) !important; color: #fff !important; }

        /* Brand font switch */
        :root {
		--font-brand: 'Poppins', 'Montserrat', 'Segoe UI', Roboto, Arial, sans-serif;
	}

		/* Apply globally */
		body,
		.title-emboss,
		.modal-title,
		.card-content h3,
		button,
		input,
		select,
		textarea,
		.label-small,
		header h1 {
			font-family: var(--font-brand) !important;
		}

		/* Headings weight and spacing to match sample */
		.title-emboss,
		.modal-title,
		.card-content h3 {
			font-weight: 800 !important;
			letter-spacing: 0 !important;
		}

		/* Ensure inputs/buttons inherit font consistently */
		input, select, textarea, button {
			font-weight: 600 !important;
		}

		/* Modal title larger, crisp */
		.modal-title {
			font-size: 2rem !important;
		}

		/* Page title a bit bolder */
		header h1 { font-weight: 800 !important; }

		/* Card title balance */
		.card-content h3 { font-size: 1rem !important; }

		/* Optional: improve text rendering */
		html, body { -webkit-font-smoothing: antialiased; -moz-osx-font-smoothing: grayscale; }

        /* Right panel = same look as left panel */
.add-panel {
    background: #e9f3e9 !important;             /* match left .panel */
    padding: 16px !important;
    border-radius: 12px !important;
    border: 1px solid rgba(0,0,0,0.04) !important;
    box-shadow: 0 6px 18px rgba(20,60,20,0.04) !important;
}

/* Title style stays embossed */
.add-panel .title-emboss { color: #1d1d1d !important; }

/* Inputs/select/textarea on the right: same pill format as left */
.add-panel .field > input[type="text"],
.add-panel .field > select,
.add-panel .field > textarea {
    background: var(--input) !important;
    color: #2b2b2b !important;
    border: none !important;
    border-radius: 26px !important;
    padding: 0 18px !important;
    height: 52px !important;                     /* proportional height */
    box-shadow: var(--inset) !important;
    font-weight: 800 !important;
    letter-spacing: .4px !important;
}
.add-panel .field > textarea {
    height: 140px !important;                    /* proportional to other pills */
    padding: 14px 18px !important;
    resize: vertical;
}
.add-panel .field > input::placeholder,
.add-panel .field > textarea::placeholder {
    text-transform: uppercase !important;
    color: #666 !important;
    font-weight: 800 !important;
    letter-spacing: .4px !important;
}

/* File input button on the right matches pill/button format */
.add-panel input[type="file"]::file-selector-button,
.add-panel input[type="file"]::-webkit-file-upload-button {
    height: 48px !important;
    border-radius: 26px !important;
    padding: 0 16px !important;
    font-weight: 900 !important;
    letter-spacing: .4px !important;
    box-shadow: 0 8px 18px rgba(0,0,0,0.12) !important;
}

/* Save button: same pill, shadow, and proportion as left action buttons */
.add-panel .save-btn {
    height: 52px !important;
    border-radius: 28px !important;
    font-weight: 900 !important;
    letter-spacing: .6px !important;
    text-transform: uppercase !important;
    box-shadow: 0 8px 18px rgba(0,0,0,0.18) !important;
    width: 100% !important;
}

/* Spacing between fields for visual rhythm */
.add-panel .field { margin-bottom: 12px !important; }

/* Equal-height columns + fill left bottom panel to align bottoms */
.controls {
	/* make both grid items share the same track height */
	align-items: stretch !important;
}
.controls-left {
	/* two rows: top auto, bottom fills remaining space */
	display: grid !important;
	grid-template-rows: auto 1fr !important;
	height: 100% !important;
}
/* make the second (PLACE INFORMATION) panel fill the left column height */
.controls-left > .panel:last-child {
	height: 100% !important;
	display: flex !important;
	flex-direction: column !important;
}
/* let content inside grow so bottom edge aligns perfectly */
.controls-left > .panel:last-child .place-info-box {
	flex: 1 1 auto !important;
}

/* ensure the right column panel stretches to the same height */
.add-panel {
	align-self: stretch !important;
	height: 100% !important;
	display: flex !important;
	flex-direction: column !important;
}

/* Smaller, consistent control heights */
:root {
  --h-sm: 34px !important;
  --h-md: 40px !important;
}

/* Left controls (already use variables) – no change needed */

/* Right panel: replace fixed heights with smaller variables */
.add-panel .field > input[type="text"],
.add-panel .field > select {
  height: var(--h-md) !important;
  border-radius: 22px !important; /* tighten radius for smaller height */
  padding: 0 14px !important;
}
.add-panel .field > textarea {
  min-height: 100px !important;   /* was 140px */
  height: auto !important;
  border-radius: 18px !important;
  padding: 10px 14px !important;
}

/* Buttons */
button.green-btn.small {
  min-height: var(--h-sm) !important;
  padding: 0 12px !important;
}
button.green-btn,
.save-btn {
  min-height: var(--h-md) !important;
  padding: 0 16px !important;
}
.add-panel .save-btn {
  height: var(--h-md) !important;  /* override previous fixed 52px */
  border-radius: 22px !important;
}

/* File input button */
input[type="file"]::file-selector-button,
input[type="file"]::-webkit-file-upload-button,
.add-panel input[type="file"]::file-selector-button,
.add-panel input[type="file"]::-webkit-file-upload-button {
  height: var(--h-sm) !important;
  padding: 0 12px !important;
  border-radius: 20px !important;
}

/* Category pill */
#categoryFilter {
  min-height: var(--h-md) !important;
  border-radius: 20px !important;
  padding-right: 38px !important;
}

/* Slightly smaller controls (final tweak) */
:root {
  --h-sm: 30px !important;  /* was 34px */
  --h-md: 36px !important;  /* was 40px */
}

/* Right panel inputs/selects */
.add-panel .field > input[type="text"],
.add-panel .field > select {
  height: var(--h-md) !important;
  border-radius: 18px !important;
  padding: 0 12px !important;
}
.add-panel .field > textarea {
  min-height: 84px !important;     /* was 100px */
  height: auto !important;
  border-radius: 14px !important;
  padding: 8px 12px !important;
}

/* Buttons (left and right) */
button.green-btn.small {
  min-height: var(--h-sm) !important;
  padding: 0 10px !important;
}
button.green-btn,
.save-btn {
  min-height: var(--h-md) !important;
  padding: 0 14px !important;
}
.add-panel .save-btn {
  height: var(--h-md) !important;
  border-radius: 18px !important;
}

/* File selector button */
input[type="file"]::file-selector-button,
input[type="file"]::-webkit-file-upload-button,
.add-panel input[type="file"]::file-selector-button,
.add-panel input[type="file"]::-webkit-file-upload-button {
  height: var(--h-sm) !important;
  padding: 0 10px !important;
  border-radius: 16px !important;
}

/* Category select pill */
#categoryFilter {
  min-height: var(--h-md) !important;
  border-radius: 18px !important;
  padding-right: 34px !important;
}

/* FINAL compact sizing */
:root {
  --h-sm: 26px !important;  /* smaller small buttons/controls */
  --h-md: 32px !important;  /* smaller regular controls */
}

/* Panels and spacing */
.panel,
.add-panel { padding: 12px !important; }
.controls { gap: 12px !important; }
.label-small { margin-bottom: 4px !important; }
.add-panel .field { margin-bottom: 8px !important; }

/* Stop forcing equal-height columns so overall height shrinks */
.controls-left {
  grid-template-rows: auto auto !important;
  height: auto !important;
}
.controls-left > .panel:last-child {
  height: auto !important;
}
.add-panel {
  align-self: start !important;
  height: auto !important;
}

/* Inputs/selects/textarea smaller pills */
.add-panel .field > input[type="text"],
.add-panel .field > select,
input.search-input,
#searchBox,
#searchStreetBox,
select#categoryFilter {
  height: var(--h-md) !important;
  border-radius: 14px !important;
  padding: 0 10px !important;
}
.add-panel .field > textarea {
  min-height: 72px !important;
  border-radius: 12px !important;
  padding: 8px 10px !important;
}

/* Buttons smaller */
button.green-btn.small {
  min-height: var(--h-sm) !important;
  padding: 0 10px !important;
  border-radius: 12px !important;
}
button.green-btn,
.save-btn {
  min-height: var(--h-md) !important;
  padding: 0 12px !important;
  border-radius: 16px !important;
}

/* File selector button smaller */
input[type="file"]::file-selector-button,
input[type="file"]::-webkit-file-upload-button {
  height: var(--h-sm) !important;
  padding: 0 8px !important;
  border-radius: 14px !important;
}

/* Category pill */
#categoryFilter {
  min-height: var(--h-md) !important;
  border-radius: 14px !important;
  padding-right: 30px !important;
}

/* Place info panel smaller */
.place-info-box {
  min-height: 96px !important;
  padding: 12px !important;
}

/* Prevent any cutting inside cards */
.card {
  height: auto !important;       /* allow content to define height */
  max-height: none !important;   /* remove hard cap */
  overflow: visible !important;  /* do not clip bottom text */
}

/* Extra breathing room at the bottom of text/content */
.card-content { padding-bottom: 16px !important; }

/* Ensure category and address never get clipped */
.card-content .category,
.card-content .address {
  white-space: nowrap !important;
  overflow: hidden !important;
  text-overflow: ellipsis !important;
  line-height: 1.35 !important;
  min-height: 1.35em !important; 
}

/* Square-ish cards */
.card {
  border-radius: 8px !important;      /* was 16px */
}
.card-visual {
  border-top-left-radius: 8px !important;
  border-top-right-radius: 8px !important;
  /* keep overflow hidden so the image corners follow the card */
  overflow: hidden !important;
}

/* ===== List of Locations header + sorting (green palette) ===== */
.locations-section {
  max-width: 1200px;
  margin: 28px auto 0;
  padding: 0 12px;
}
.locs-header {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-bottom: 12px;
}
.locs-pin {
  font-size: 28px;
  line-height: 1;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 32px;
  height: 32px;
}
.locs-pin svg { width: 28px; height: 28px; display: block; filter: drop-shadow(0 2px 2px rgba(0,0,0,0.18)); }
.locs-title {
  margin: 0;
  text-transform: uppercase;
  font-weight: 900;
  letter-spacing: 1px;
  color: #111;
  text-shadow: 0 4px 0 rgba(0,0,0,0.25);
  font-family: var(--font-brand, 'Poppins', 'Montserrat', 'Segoe UI', Arial, sans-serif);
}

/* Sorting area */
.sorting-bar.fancy-sort {
  display: grid;
  gap: 8px;
  margin: 10px 0 8px 0;
}
.sort-row {
  display: flex;
  align-items: center;
  gap: 12px;
}
.sort-label,
.showing-key,
.sep {
  text-transform: uppercase;
  font-weight: 800;
  letter-spacing: .6px;
  color: #111;
  text-shadow: 0 2px 0 rgba(0,0,0,0.18);
  font-family: var(--font-brand, 'Poppins', 'Montserrat', 'Segoe UI', Arial, sans-serif);
}

/* Green pill select (use brand palette) */
.sort-select {
  appearance: none;
  -webkit-appearance: none;
  -moz-appearance: none;
  background: var(--brand-600);
  color: #fff;
  border: none;
  border-radius: 16px;
  padding: 8px 40px 8px 14px;
  font-weight: 800;
  text-transform: uppercase;
  letter-spacing: .6px;
  box-shadow: 0 8px 18px rgba(50,63,39,0.20);
  cursor: pointer;
  background-image:
    linear-gradient(45deg, transparent 50%, #fff 50%),
    linear-gradient(135deg, #fff 50%, transparent 50%);
  background-position:
    calc(100% - 22px) calc(50% + 1px),
    calc(100% - 16px) calc(50% + 1px);
  background-size: 6px 6px, 6px 6px;
  background-repeat: no-repeat;
}
.sort-select:hover { background: var(--brand-700); }

.showing-row {
  display: flex;
  align-items: baseline;
  gap: 8px;
}
.showing-value {
  text-transform: uppercase;
  font-weight: 800;
  letter-spacing: .6px;
  color: #1a1a1a;
  text-shadow: 0 2px 0 rgba(0,0,0,0.18);
  font-family: var(--font-brand, 'Poppins', 'Montserrat', 'Segoe UI', Arial, sans-serif);
}

/* Card size overrides */
:root {
  --card-min: 340px;           /* target card width */
  --card-gap: 16px;            /* spacing between cards */
  --card-visual-h: 220px;      /* image block height */
}

/* Grid: make each card "this big" */
.places {
  grid-template-columns: repeat(auto-fill, minmax(var(--card-min), 1fr)) !important;
  gap: var(--card-gap) !important;
  max-width: 1200px !important;  /* align with header container */
  padding: 0 !important;
  margin: 24px auto !important;
}

/* Card: keep auto height so text never gets cut */
.card {
  width: 100% !important;
  height: auto !important;
  max-height: none !important;
}

/* Image block height for consistent look */
.card-visual {
  height: var(--card-visual-h) !important;
}

/* Responsive tweak for small screens */
@media (max-width: 600px) {
  :root { --card-min: 280px; --card-visual-h: 180px; }
  .places { grid-template-columns: 1fr !important; }
}

/* Force 4 cards per row on desktop */
.places { 
  grid-template-columns: repeat(4, minmax(0, 1fr)) !important; 
}

/* Responsive fallbacks */
@media (max-width: 1200px) {
  .places { grid-template-columns: repeat(3, minmax(0, 1fr)) !important; }
}
@media (max-width: 900px) {
  .places { grid-template-columns: repeat(2, minmax(0, 1fr)) !important; }
}
@media (max-width: 520px) {
  .places { grid-template-columns: 1fr !important; }
}

/* Sort/Filter: keep in one line and shorten the dropdown */
.sort-row { align-items: center !important; gap: 12px !important; }
.sort-label { white-space: nowrap !important; }
.sort-select {
  width: 260px !important;         /* make it short */
  flex: 0 0 260px !important;       /* prevent stretching */
}

/* Mobile fallback: allow full width and wrapping */
@media (max-width: 600px) {
  .sort-row { flex-wrap: wrap !important; }
  .sort-select { width: 100% !important; flex: 1 1 100% !important; }
}

/* --- Modal Design to match screenshot --- */
        .modal {
            display: none;
            position: fixed;
            z-index: 9999;
            left: 0; top: 0; width: 100vw; height: 100vh;
            background: rgba(30,40,50,0.55);
            backdrop-filter: blur(6px);
            -webkit-backdrop-filter: blur(6px);
            transition: background 0.2s;
            overflow-y: auto;
        }
        .modal-content {
            width: 520px;
            max-width: 96vw;
            margin: 40px auto;
            background: #fff;
            border-radius: 28px;
            overflow: hidden;
            box-shadow: 0 24px 64px rgba(30,40,60,0.22);
            position: relative;
            font-family: 'Montserrat', 'Segoe UI', Roboto, Arial, sans-serif;
            padding: 0;
            animation: modalPop 0.22s cubic-bezier(.5,1.5,.5,1);
        }
        @keyframes modalPop {
            0% { transform: scale(.92); opacity: 0; }
            100% { transform: scale(1); opacity: 1; }
        }
        .modal-hero {
            position: relative;
            width: 100%;
            height: 340px; /* increased from 220px */
            background: #f4f4f4;
            overflow: hidden;
        }
        .modal-hero img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            display: block;
        }
        .modal-badge {
            position: absolute;
            left: 18px;
            top: 18px;
            background: #ffe07a;
            color: #222;
            padding: 8px 22px;
            border-radius: 10px;
            font-weight: 700;
            font-size: 15px;
            box-shadow: 0 6px 18px rgba(10,30,10,0.08);
            letter-spacing: 0.5px;
            font-family: inherit;
        }
        .close-modal {
            position: absolute;
            right: 18px;
            top: 18px;
            width: 38px;
            height: 38px;
            border-radius: 50%;
            background: rgba(255,255,255,0.98);
            border: none;
            font-size: 22px;
            line-height: 1;
            cursor: pointer;
            box-shadow: 0 6px 18px rgba(0,0,0,0.10);
            display: flex;
            align-items: center;
            justify-content: center;
            transition: background 0.18s;
        }
        .close-modal:hover {
            background: #e74c3c;
            color: #fff;
        }
        .modal-body {
            padding: 32px 32px 24px 32px;
        }
        .modal-title {
            margin: 0 0 10px 0;
            font-size: 2.2rem;
            font-weight: 800;
            color: #222;
            font-family: 'Montserrat', 'Segoe UI', Arial, sans-serif;
            line-height: 1.1;
        }
        .modal-info-row {
            margin-bottom: 10px;
            font-size: 16px;
            color: #444;
            font-family: inherit;
        }
        .modal-info-row strong {
            color: #222;
            font-weight: 700;
            font-family: inherit;
        }
        .modal-description {
            margin: 12px 0 18px 0;
            color: #484c45;
            font-size: 16px;
            line-height: 1.55;
            font-family: inherit;
        }
        .modal-actions {
            display: flex;
            gap: 14px;
            justify-content: flex-start;
            margin-top: 18px;
        }
        .modal-delete {
            background: #4b5a3a;
            color: #fff;
            border: none;
            padding: 12px 28px;
            border-radius: 8px;
            cursor: pointer;
            font-weight: 700;
            font-size: 16px;
            transition: background 0.18s;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .modal-delete:hover {
            background: #2f3a1f;
        }
        @media (max-width: 600px) {
            .modal-content { width: 98vw; margin: 10px auto; }
            .modal-hero { height: 120px; }
            .modal-body { padding: 16px 10px 12px 10px; }
            .modal-title { font-size: 1.2rem; }
        }

        /* === Green palette (Tailwind-like) === */
:root {
    --g50:  #f0fdf4;
    --g100: #dcfce7;
    --g200: #bbf7d0;
    --g300: #86efac;
    --g400: #4ade80;
    --g500: #22c55e;
    --g600: #16a34a;
    --g700: #15803d;
    --g800: #166534;
    --g900: #14532d;

    --green: var(--g600);
    --green-600: var(--g600);
    --green-700: var(--g700);
    --green-800: var(--g800);
    --green-900: var(--g900);
}

/* Header */
header { background: var(--green-800) !important; }

/* Primary buttons */
button.green-btn,
.save-btn {
    background: var(--green-600) !important;
    box-shadow: 0 8px 18px rgba(21,128,61,0.25) !important;
}
button.green-btn:hover,
.save-btn:hover { background: var(--green-700) !important; }

/* Category select pill */
#categoryFilter {
    background: var(--green-600) !important;
    box-shadow: 0 6px 14px rgba(21,128,61,0.25) !important;
    color: #fff !important;
}

/* See more button */
.see-more-btn {
    background: var(--green-700) !important;
    box-shadow: 0 6px 14px rgba(21,128,61,0.20) !important;
}
.see-more-btn:hover { background: var(--green-800) !important; }

/* Place info box to light green */
.place-info-box {
    background: var(--g100) !important;
    color: var(--green-900) !important;
}

/* Modal badge and actions */
.modal-badge {
    background: var(--g100) !important;
    color: var(--green-800) !important;
}

/* Delete as green action (per provided design) */
.modal-delete {
    background: var(--green-700) !important;
    color: #fff !important;
    box-shadow: 0 8px 18px rgba(21,128,61,0.20) !important;
}
.modal-delete:hover { background: var(--green-800) !important; }

/* Close (X) hover stays greeny to match palette */
.close-modal:hover {
    background: var(--green-700) !important;
    color: #fff !important;
}

/* === Brand color (from image) overrides === */
:root{
  --brand: #4B5E3A;       /* main */
  --brand-600: #4B5E3A;   /* base */
  --brand-700: #3F4F31;   /* darker hover */
  --brand-800: #323F27;   /* darkest */
  --brand-100: #E7EDE0;   /* soft tint */
}

/* Header */
header{ background: var(--brand-800) !important; }

/* Primary actions */
button.green-btn,
.save-btn{
  background: var(--brand-600) !important;
  box-shadow: 0 8px 18px rgba(50,63,39,0.25) !important;
}
button.green-btn:hover,
.save-btn:hover{ background: var(--brand-700) !important; }

/* Category select pill */
#categoryFilter{
  background: var(--brand-600) !important;
  color:#fff !important;
  box-shadow: 0 6px 14px rgba(50,63,39,0.22) !important;
}

/* See more button */
.see-more-btn{
  background: var(--brand-700) !important;
  box-shadow: 0 6px 14px rgba(50,63,39,0.20) !important;
}
.see-more-btn:hover{ background: var(--brand-800) !important; }

/* Info panel tint */
.place-info-box{
  background: var(--brand-100) !important;
  color: var(--brand-800) !important;
}

/* Modal accents */
.modal-badge{
  background: var(--brand-100) !important;
  color: var(--brand-800) !important;
}
.modal-delete{
  background: var(--brand-700) !important;
  color:#fff !important;
}
.modal-delete:hover{ background: var(--brand-800) !important; }
.close-modal:hover{
  background: var(--brand-700) !important;
  color:#fff !important;
}

/* --- Modal info colors to match brand palette --- */
.modal-info-row { 
    color: var(--brand-700) !important; /* values (address text, description text, coords) */
}
.modal-info-row strong {
    color: var(--brand-800) !important; /* labels (Address:, Description:, Latitude:, Longitude:) */
}
.modal-description {
    color: var(--brand-700) !important; /* paragraph description */
}

/* File input button: match brand swatch color */
input[type="file"]::file-selector-button,
input[type="file"]::-webkit-file-upload-button {
    background: var(--brand-600) !important; /* dark green from swatch */
    color: #fff !important;
    border: none !important;
    border-radius: 22px !important;
    padding: 10px 16px !important;
    font-weight: 900 !important;
    cursor: pointer !important;
    box-shadow: 0 8px 18px rgba(50,63,39,0.25) !important;
}
input[type="file"]::file-selector-button:hover,
input[type="file"]::-webkit-file-upload-button:hover {
    background: var(--brand-700) !important; /* hover shade */
}

/* === Consistent theme overrides (font, color, proportions) === */
		:root {
			/* spacing and rounding */
			--radius-md: 14px;
			--radius-lg: 18px;
			--h-sm: 36px;
			--h-md: 44px;

			/* brand colors (already defined above; re-assert for consistency) */
			--brand: #4B5E3A;
			--brand-600: #4B5E3A;
			--brand-700: #3F4F31;
			--brand-800: #323F27;
			--brand-100: #E7EDE0;
		}

		/* Panels and info box rounding consistency */
		.panel, .add-panel { border-radius: var(--radius-lg) !important; }
		.place-info-box {
			border-radius: var(--radius-lg) !important;
			background: var(--brand-100) !important;
			color: var(--brand-800) !important;
		}

		/* Headings */
		.title-emboss { color: var(--brand-800) !important; }

		/* Inputs/selects/textarea proportional height + weight */
		input.search-input, input#searchStreetBox, #searchBox,
		input[type="text"], select, textarea {
			border-radius: var(--radius-md) !important;
			height: var(--h-md) !important;
			font-weight: 700 !important;
		}
		textarea { min-height: 110px !important; height: auto !important; }

		/* Category select pill and its proportions */
		#categoryFilter {
			min-height: var(--h-md) !important;
			border-radius: var(--radius-md) !important;
			font-weight: 800 !important;
			letter-spacing: .4px !important;
		}

		/* Primary buttons (Reset/Search/Save) */
		button.green-btn, .save-btn {
			min-height: var(--h-md) !important;
			border-radius: 22px !important;
			background: var(--brand-600) !important;
		}
		button.green-btn.small { min-height: var(--h-sm) !important; border-radius: var(--radius-md) !important; }
		button.green-btn:hover, .save-btn:hover { background: var(--brand-700) !important; }

		/* File input button consistent with brand */
		input[type="file"]::file-selector-button,
		input[type="file"]::-webkit-file-upload-button {
			min-height: var(--h-sm) !important;
			border-radius: 22px !important;
			background: var(--brand-600) !important;
			color: #fff !important;
		}
		input[type="file"]::file-selector-button:hover,
		input[type="file"]::-webkit-file-upload-button:hover {
			background: var(--brand-700) !important;
		}

		/* Card action button */
		.see-more-btn {
			min-height: var(--h-sm) !important;
			border-radius: var(--radius-md) !important;
			background: var(--brand-700) !important;
		}
		.see-more-btn:hover { background: var(--brand-800) !important; }

		/* Modal typography and colors */
		.modal-title { font-family: 'Montserrat', 'Segoe UI', Arial, sans-serif !important; }
		.modal-badge { background: var(--brand-100) !important; color: var(--brand-800) !important; }
		.modal-info-row { color: var(--brand-700) !important; }
		.modal-info-row strong { color: var(--brand-800) !important; }
		.modal-description { color: var(--brand-700) !important; }
		.modal-delete { background: var(--brand-700) !important; }
		.modal-delete:hover { background: var(--brand-800) !important; }
		.close-modal:hover { background: var(--brand-700) !important; color: #fff !important; }

        /* Brand font switch */
        :root {
		--font-brand: 'Poppins', 'Montserrat', 'Segoe UI', Roboto, Arial, sans-serif;
	}

		/* Apply globally */
		body,
		.title-emboss,
		.modal-title,
		.card-content h3,
		button,
		input,
		select,
		textarea,
		.label-small,
		header h1 {
			font-family: var(--font-brand) !important;
		}

		/* Headings weight and spacing to match sample */
		.title-emboss,
		.modal-title,
		.card-content h3 {
			font-weight: 800 !important;
			letter-spacing: 0 !important;
		}

		/* Ensure inputs/buttons inherit font consistently */
		input, select, textarea, button {
			font-weight: 600 !important;
		}

		/* Modal title larger, crisp */
		.modal-title {
			font-size: 2rem !important;
		}

		/* Page title a bit bolder */
		header h1 { font-weight: 800 !important; }

		/* Card title balance */
		.card-content h3 { font-size: 1rem !important; }

		/* Optional: improve text rendering */
		html, body { -webkit-font-smoothing: antialiased; -moz-osx-font-smoothing: grayscale; }

        /* Right panel = same look as left panel */
.add-panel {
    background: #e9f3e9 !important;             /* match left .panel */
    padding: 16px !important;
    border-radius: 12px !important;
    border: 1px solid rgba(0,0,0,0.04) !important;
    box-shadow: 0 6px 18px rgba(20,60,20,0.04) !important;
}

/* Title style stays embossed */
.add-panel .title-emboss { color: #1d1d1d !important; }

/* Inputs/select/textarea on the right: same pill format as left */
.add-panel .field > input[type="text"],
.add-panel .field > select,
.add-panel .field > textarea {
    background: var(--input) !important;
    color: #2b2b2b !important;
    border: none !important;
    border-radius: 26px !important;
    padding: 0 18px !important;
    height: 52px !important;                     /* proportional height */
    box-shadow: var(--inset) !important;
    font-weight: 800 !important;
    letter-spacing: .4px !important;
}
.add-panel .field > textarea {
    height: 140px !important;                    /* proportional to other pills */
    padding: 14px 18px !important;
    resize: vertical;
}
.add-panel .field > input::placeholder,
.add-panel .field > textarea::placeholder {
    text-transform: uppercase !important;
    color: #666 !important;
    font-weight: 800 !important;
    letter-spacing: .4px !important;
}

/* File input button on the right matches pill/button format */
.add-panel input[type="file"]::file-selector-button,
.add-panel input[type="file"]::-webkit-file-upload-button {
    height: 48px !important;
    border-radius: 26px !important;
    padding: 0 16px !important;
    font-weight: 900 !important;
    letter-spacing: .4px !important;
    box-shadow: 0 8px 18px rgba(0,0,0,0.12) !important;
}

/* Save button: same pill, shadow, and proportion as left action buttons */
.add-panel .save-btn {
    height: 52px !important;
    border-radius: 28px !important;
    font-weight: 900 !important;
    letter-spacing: .6px !important;
    text-transform: uppercase !important;
    box-shadow: 0 8px 18px rgba(0,0,0,0.18) !important;
    width: 100% !important;
}

/* Spacing between fields for visual rhythm */
.add-panel .field { margin-bottom: 12px !important; }

/* Equal-height columns + fill left bottom panel to align bottoms */
.controls {
	/* make both grid items share the same track height */
	align-items: stretch !important;
}
.controls-left {
	/* two rows: top auto, bottom fills remaining space */
	display: grid !important;
	grid-template-rows: auto 1fr !important;
	height: 100% !important;
}
/* make the second (PLACE INFORMATION) panel fill the left column height */
.controls-left > .panel:last-child {
	height: 100% !important;
	display: flex !important;
	flex-direction: column !important;
}
/* let content inside grow so bottom edge aligns perfectly */
.controls-left > .panel:last-child .place-info-box {
	flex: 1 1 auto !important;
}

/* ensure the right column panel stretches to the same height */
.add-panel {
	align-self: stretch !important;
	height: 100% !important;
	display: flex !important;
	flex-direction: column !important;
}

/* Smaller, consistent control heights */
:root {
  --h-sm: 34px !important;
  --h-md: 40px !important;
}

/* Left controls (already use variables) – no change needed */

/* Right panel: replace fixed heights with smaller variables */
.add-panel .field > input[type="text"],
.add-panel .field > select {
  height: var(--h-md) !important;
  border-radius: 22px !important; /* tighten radius for smaller height */
  padding: 0 14px !important;
}
.add-panel .field > textarea {
  min-height: 100px !important;   /* was 140px */
  height: auto !important;
  border-radius: 18px !important;
  padding: 10px 14px !important;
}

/* Buttons */
button.green-btn.small {
  min-height: var(--h-sm) !important;
  padding: 0 12px !important;
}
button.green-btn,
.save-btn {
  min-height: var(--h-md) !important;
  padding: 0 16px !important;
}
.add-panel .save-btn {
  height: var(--h-md) !important;  /* override previous fixed 52px */
  border-radius: 22px !important;
}

/* File input button */
input[type="file"]::file-selector-button,
input[type="file"]::-webkit-file-upload-button,
.add-panel input[type="file"]::file-selector-button,
.add-panel input[type="file"]::-webkit-file-upload-button {
  height: var(--h-sm) !important;
  padding: 0 12px !important;
  border-radius: 20px !important;
}

/* Category pill */
#categoryFilter {
  min-height: var(--h-md) !important;
  border-radius: 20px !important;
  padding-right: 38px !important;
}

/* Slightly smaller controls (final tweak) */
:root {
  --h-sm: 30px !important;  /* was 34px */
  --h-md: 36px !important;  /* was 40px */
}

/* Right panel inputs/selects */
.add-panel .field > input[type="text"],
.add-panel .field > select {
  height: var(--h-md) !important;
  border-radius: 18px !important;
  padding: 0 12px !important;
}
.add-panel .field > textarea {
  min-height: 84px !important;     /* was 100px */
  height: auto !important;
  border-radius: 14px !important;
  padding: 8px 12px !important;
}

/* Buttons (left and right) */
button.green-btn.small {
  min-height: var(--h-sm) !important;
  padding: 0 10px !important;
}
button.green-btn,
.save-btn {
  min-height: var(--h-md) !important;
  padding: 0 14px !important;
}
.add-panel .save-btn {
  height: var(--h-md) !important;
  border-radius: 18px !important;
}

/* File selector button */
input[type="file"]::file-selector-button,
input[type="file"]::-webkit-file-upload-button,
.add-panel input[type="file"]::file-selector-button,
.add-panel input[type="file"]::-webkit-file-upload-button {
  height: var(--h-sm) !important;
  padding: 0 10px !important;
  border-radius: 16px !important;
}

/* Category select pill */
#categoryFilter {
  min-height: var(--h-md) !important;
  border-radius: 18px !important;
  padding-right: 34px !important;
}

/* FINAL compact sizing */
:root {
  --h-sm: 26px !important;  /* smaller small buttons/controls */
  --h-md: 32px !important;  /* smaller regular controls */
}

/* Panels and spacing */
.panel,
.add-panel { padding: 12px !important; }
.controls { gap: 12px !important; }
.label-small { margin-bottom: 4px !important; }
.add-panel .field { margin-bottom: 8px !important; }

/* Stop forcing equal-height columns so overall height shrinks */
.controls-left {
  grid-template-rows: auto auto !important;
  height: auto !important;
}
.controls-left > .panel:last-child {
  height: auto !important;
}
.add-panel {
  align-self: start !important;
  height: auto !important;
}

/* Inputs/selects/textarea smaller pills */
.add-panel .field > input[type="text"],
.add-panel .field > select,
input.search-input,
#searchBox,
#searchStreetBox,
select#categoryFilter {
  height: var(--h-md) !important;
  border-radius: 14px !important;
  padding: 0 10px !important;
}
.add-panel .field > textarea {
  min-height: 72px !important;
  border-radius: 12px !important;
  padding: 8px 10px !important;
}

/* Buttons smaller */
button.green-btn.small {
  min-height: var(--h-sm) !important;
  padding: 0 10px !important;
  border-radius: 12px !important;
}
button.green-btn,
.save-btn {
  min-height: var(--h-md) !important;
  padding: 0 12px !important;
  border-radius: 16px !important;
}

/* File selector button smaller */
input[type="file"]::file-selector-button,
input[type="file"]::-webkit-file-upload-button {
  height: var(--h-sm) !important;
  padding: 0 8px !important;
  border-radius: 14px !important;
}

/* Category pill */
#categoryFilter {
  min-height: var(--h-md) !important;
  border-radius: 14px !important;
  padding-right: 30px !important;
}

/* Place info panel smaller */
.place-info-box {
  min-height: 96px !important;
  padding: 12px !important;
}

/* Prevent any cutting inside cards */
.card {
  height: auto !important;       /* allow content to define height */
  max-height: none !important;   /* remove hard cap */
  overflow: visible !important;  /* do not clip bottom text */
}

/* Extra breathing room at the bottom of text/content */
.card-content { padding-bottom: 16px !important; }

/* Ensure category and address never get clipped */
.card-content .category,
.card-content .address {
  white-space: normal !important;
  overflow: visible !important;
  text-overflow: unset !important;
  line-height: 1.4 !important;
}

/* Square-ish cards */
.card {
  border-radius: 8px !important;      /* was 16px */
}
.card-visual {
  border-top-left-radius: 8px !important;
  border-top-right-radius: 8px !important;
  /* keep overflow hidden so the image corners follow the card */
  overflow: hidden !important;
}
    /* New card shadow + Samsung-edge style */
    .card {
      position: relative; /* allow pseudo elements */
      overflow: visible !important;
      box-shadow: 0 14px 34px rgba(15,60,15,0.10), 0 6px 18px rgba(0,0,0,0.06);
      transition: transform 0.22s cubic-bezier(.2,.9,.2,1), box-shadow 0.22s;
    }
    .card:hover {
      transform: translateY(-10px) rotateZ(-0.1deg);
      box-shadow: 0 30px 70px rgba(15,60,15,0.14), 0 8px 22px rgba(0,0,0,0.08);
    }

    /* Samsung "edge" curved side effect: right-side pill */
    .card::after {
      content: "";
      position: absolute;
      right: -28px;
      top: 6%;
      width: 56px;
      height: 88%;
      background: linear-gradient(180deg, rgba(255,255,255,0.95), rgba(245,245,245,0.95));
      border-radius: 32px;
      box-shadow: inset -8px 0 18px rgba(0,0,0,0.06), 0 18px 38px rgba(0,0,0,0.06);
      pointer-events: none;
      z-index: 2;
      transform: translateZ(0);
    }

    /* If you prefer the curved side on the left, add .edge-left */
    .card.edge-left::after {
      right: auto;
      left: -28px;
      box-shadow: inset 8px 0 18px rgba(0,0,0,0.06), 0 18px 38px rgba(0,0,0,0.06);
    }

    /* Make sure visual content doesn't get hidden behind the edge */
    .card-visual, .card-content { position: relative; z-index: 3; }

    /* Reduce overlap on small screens */
    @media (max-width: 520px) {
      .card::after, .card.edge-left::after { display: none; }
    }
    /* Refine: Samsung-like inner curved edge on the image (not an external pill) */
    /* Disable previous protruding edge */
    .card::after, .card.edge-left::after { display: none !important; }

    /* Add curved inner highlight + shadow band on the right inside the image */
    .card-visual { position: relative; overflow: hidden; }
    /* subtle inner shadow along the right edge */
    .card-visual::after {
      content: "";
      position: absolute;
      right: 0;
      top: 3%;
      width: 34px;           /* thickness of the dark band */
      height: 94%;
      pointer-events: none;
      border-top-left-radius: 24px;
      border-bottom-left-radius: 24px;
      background: linear-gradient(to left,
             rgba(0,0,0,0.22) 0%,
             rgba(0,0,0,0.12) 38%,
             rgba(0,0,0,0.00) 72%);
      opacity: .85;
      z-index: 2;
    }
    /* glossy highlight just inside the shadow to mimic glass curvature */
    .card-visual::before {
      content: "";
      position: absolute;
      right: 10px;
      top: 6%;
      width: 14px;           /* thickness of the bright band */
      height: 88%;
      pointer-events: none;
      border-radius: 999px;
      background: linear-gradient(180deg,
             rgba(255,255,255,0.90) 0%,
             rgba(255,255,255,0.60) 50%,
             rgba(255,255,255,0.85) 100%);
      mix-blend-mode: screen;
      opacity: .65;
      filter: blur(.2px);
      z-index: 3;
    }

    /* Optional: a very soft inset to deepen the edge overall */
    .card-visual { box-shadow: inset -6px 0 18px rgba(0,0,0,0.06); }

    /* Keep the favorite button above the overlays */
    .favorite-icon { position: absolute; z-index: 4; }
    /* ========= 3D card effect (tilt + parallax) ========= */
  /* Remove all previous custom edge overlays */
  .card-visual::before, .card-visual::after,
  .edge-right .card-visual::before, .edge-right .card-visual::after,
  .edge-left .card-visual::before, .edge-left .card-visual::after { display: none !important; content: none !important; }

    /* Perspective on the grid so child transforms feel 3D */
    .places { perspective: 1000px; }

    .card {
      transform-style: preserve-3d;
      will-change: transform;
      transform: rotateX(var(--rx, 0deg)) rotateY(var(--ry, 0deg));
    }
    /* Keep hover lift but include 3D rotations */
    .card:hover {
      transform: translateY(-8px) rotateZ(-0.1deg) rotateX(var(--rx, 0deg)) rotateY(var(--ry, 0deg));
    }

    /* Image and content pop out slightly on hover/interaction */
    .card-visual img {
      transform: translateZ(var(--dz-img, 0px)) scale(1.02);
      transform-origin: center;
      transition: transform .25s ease;
    }
    .card-content {
      transform: translateZ(var(--dz-content, 0px));
      transition: transform .25s ease;
    }
    /* Soft platform shadow below the card to emphasize depth */
    .card::before {
      content: "";
      position: absolute;
      left: 10%;
      right: 10%;
      bottom: -14px;
      height: 18px;
      background: radial-gradient(ellipse at center, rgba(0,0,0,0.24) 0%, rgba(0,0,0,0.06) 40%, rgba(0,0,0,0.0) 70%);
      filter: blur(4px);
      z-index: 0;
      pointer-events: none;
    }

    /* Respect reduced motion */
    @media (prefers-reduced-motion: reduce) {
      .card, .card * { transition: none !important; }
    }
  /* Simple black outline like the reference */
  .card { border: 2px solid #000 !important; border-radius: 16px !important; box-shadow: none !important; }
  .card-visual { border-top-left-radius: 16px !important; border-top-right-radius: 16px !important; overflow: hidden !important; }
  /* tighten the favorite badge shadow so outline remains crisp */
  .favorite-icon { box-shadow: 0 4px 10px rgba(0,0,0,0.08) !important; }

    /* Carousel controls */
    .carousel-btn {
      position: absolute;
      top: 50%;
      transform: translateY(-50%);
      background: rgba(0,0,0,0.45);
      color: #fff;
      border: none;
      width: 34px;
      height: 34px;
      border-radius: 50%;
      display: flex;
      align-items: center;
      justify-content: center;
      cursor: pointer;
      z-index: 4;
    }
    .carousel-btn:hover{ background: rgba(0,0,0,0.6); }
    .carousel-btn.prev { left: 8px; }
    .carousel-btn.next { right: 8px; }
    .carousel-dots {
      position: absolute;
      left: 0; right: 0; bottom: 8px;
      display: flex; gap: 6px; justify-content: center; z-index: 4;
    }
    .carousel-dots .dot {
      width: 8px; height: 8px; border-radius: 50%; background: rgba(255,255,255,0.7);
      border: 1px solid rgba(0,0,0,0.2);
      cursor: pointer;
    }
    .carousel-dots .dot.active { background: #fff; }

  /* Right-side Category: match left-side Category filter styling */
  .add-panel select[name="category"] {
    appearance: none !important;
    -webkit-appearance: none !important;
    -moz-appearance: none !important;
    background: var(--brand-600) !important;
    color: #fff !important;
    border: none !important;
    box-shadow: 0 6px 14px rgba(50,63,39,0.22) !important; /* same as left */
    height: var(--h-md) !important;
    border-radius: 14px !important;
    padding: 0 34px 0 12px !important; /* leave room for chevrons */
    font-weight: 800 !important;
    letter-spacing: .4px !important;
    cursor: pointer !important;
    background-image:
      linear-gradient(45deg, transparent 50%, #fff 50%),
      linear-gradient(135deg, #fff 50%, transparent 50%);
    background-position:
      calc(100% - 18px) calc(50% + 1px),
      calc(100% - 12px) calc(50% + 1px);
    background-size: 6px 6px, 6px 6px;
    background-repeat: no-repeat;
  }
  .add-panel select[name="category"]:hover { background: var(--brand-700) !important; }
  
  /* Final override: Address = 3 lines clamp, Category = 1 line */
  .card-content .address {
    white-space: normal !important;
    overflow: hidden !important;
    text-overflow: ellipsis !important;
    display: -webkit-box !important;
    line-clamp: 2 !important;
    -webkit-line-clamp: 2 !important;
    -webkit-box-orient: vertical !important;
    line-height: 1.35 !important;
    /* no reserved height: grows to a second line only when needed */
    word-break: break-word !important;
    overflow-wrap: anywhere !important;
  }
  /* Even more specific selector to win cascade in case of duplicates */
  .places .card .card-content > p.address {
    white-space: normal !important;
    overflow: hidden !important;
    text-overflow: ellipsis !important;
    display: -webkit-box !important;
    line-clamp: 2 !important;
    -webkit-line-clamp: 2 !important;
    -webkit-box-orient: vertical !important;
    line-height: 1.35 !important;
    /* no reserved height: grows to a second line only when needed */
    word-break: break-word !important;
    overflow-wrap: anywhere !important;
  }
  .card-content .category {
    white-space: nowrap !important;
    overflow: hidden !important;
    text-overflow: ellipsis !important;
    line-height: 1.35 !important;
    min-height: 1.35em !important;
  }
  /* Final override for title: on-demand 2 lines, no reserved height */
  .card .card-content > h3 {
    display: -webkit-box !important;
    -webkit-box-orient: vertical !important;
    -webkit-line-clamp: 2 !important;
    line-clamp: 2 !important;
    overflow: hidden !important;
    text-overflow: ellipsis !important;
    line-height: 1.2 !important;
  }
    </style>
</head>
<body>
<header>
    <h1>🛠 Admin Panel - Travel Map</h1>
</header>

<!-- Left Sidebar (brand green) -->
<aside class="sidebar" role="navigation" aria-label="Sidebar Navigation">
  <div class="sb-header">
    <div class="sb-logo"><img src="uploads/Logo.png" alt="Journeolink logo"></div>
    <div class="sb-title">Journeolink</div>
  </div>
  <nav class="sb-nav">
  <a class="sb-item active" href="admin.php" aria-current="page">
      <span class="sb-icon" aria-hidden="true">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M3 3h8v8H3V3zm10 0h8v8h-8V3zM3 13h8v8H3v-8zm10 0h8v8h-8v-8z" fill="#EAEFE6"/></svg>
      </span>
      Dashboard
    </a>
    <div class="sb-divider"></div>
    <div class="sb-section">
      <div class="sb-section-title">Business</div>
      <div class="sb-list">
  <a class="sb-item" href="admonBusOverview.php"><span class="sb-icon" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M3 10l9-7 9 7v9a1 1 0 01-1 1h-5v-6H9v6H4a1 1 0 01-1-1v-9z" fill="#EAEFE6"/></svg></span>Accounts</a>
        <a class="sb-item" href="#"><span class="sb-icon" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M4 4h16v4H4V4zm0 6h10v4H4v-4zm0 6h16v4H4v-4z" fill="#EAEFE6"/></svg></span>Applications</a>
      </div>
    </div>
    
  </nav>

  <div class="sb-footer">
    <div class="sb-divider"></div>
    <a class="sb-item" href="#"><span class="sb-icon" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M16 17v-2H7V9h9V7l4 4-4 4zM4 5h8V3H4a2 2 0 00-2 2v14a2 2 0 002 2h8v-2H4V5z" fill="#EAEFE6"/></svg></span>Log Out</a>
  </div>
  </aside>

<!-- Replace old container/sidebar/map with new hero + controls layout -->
<div class="hero-wrap">
    <div class="hero-map" id="heroMapWrap">
        <!-- Use the same map div but styled as hero-map -->
        <div id="map" style="width:100%;height:100%;"></div>
    </div>
</div>

<div class="controls">
    <div class="controls-left">
        <div class="panel">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;">
                <div class="title-emboss">MAP CONTROLS</div>
                <button class="green-btn small" onclick="resetMap()">Reset Map</button>
            </div>

            <div class="label-small">Filter by category:</div>
            <div style="display:flex;gap:10px;margin-bottom:10px;">
                <select id="categoryFilter" onchange="filterByCategory()">
                    <option value="all">All</option>
                    <option value="landmark">Landmarks & Parks</option>
                    <option value="food">Foods & Tambay Spots</option>
                    <option value="arts">Arts & Culture</option>
                    <option value="mall">Malls & Entertainment</option>
                </select>
            </div>

            <div class="label-small">Search for a place</div>
            <div style="display:flex;gap:8px;margin-bottom:8px;">
                <input id="searchBox" class="search-input" placeholder="Search for a place...">
                <button class="green-btn small" onclick="searchPlace()">Search</button>
            </div>

            <div class="label-small">Search by street</div>
            <div style="display:flex;gap:8px;">
                <input id="searchStreetBox" class="search-input" placeholder="Search by street...">
                <button class="green-btn small" onclick="searchStreet()">Search</button>
            </div>
        </div>

        <div class="panel">
            <div class="title-emboss" style="margin-bottom:8px;">PLACE INFORMATION</div>
            <div class="place-info-box" id="placeInfo">ℹ️ Click a marker or check a place to see details here.</div>
        </div>
    </div>

  <div class="add-panel" id="addPanel">
        <h3 class="title-emboss">ADD NEW PLACE</h3>
        <form action="admin.php" method="POST" enctype="multipart/form-data">
            <div class="field">
                <div class="label-small">Place Name</div>
                <input type="text" name="name" placeholder="Place Name" required>
            </div>
            <div class="field">
                <div class="label-small">Street / Address</div>
                <input type="text" name="street" id="street" placeholder="Street / Address" required>
            </div>
            <div class="field">
                <div class="label-small">Category</div>
                <select name="category" required>
                    <option value="landmark">Landmarks & Parks</option>
                    <option value="food">Foods & Tambay Spots</option>
                    <option value="arts">Arts & Culture</option>
                    <option value="mall">Malls & Entertainment</option>
                </select>
            </div>
            <div class="field">
                <div class="label-small">Description</div>
                <textarea name="description" placeholder="Description" rows="3"></textarea>
            </div>
            <div class="field">
                <div class="label-small">Latitude</div>
                <input type="text" name="latitude" id="lat" placeholder="Latitude" required readonly>
            </div>
            <div class="field">
                <div class="label-small">Longitude</div>
                <input type="text" name="longitude" id="lng" placeholder="Longitude" required readonly>
            </div>
            <div class="field">
                <div class="label-small">Photo</div>
                <input type="file" name="photo">
            </div>
            <div class="field">
                <button type="submit" name="submit" class="save-btn">Save Location</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal for Place Info -->
<div id="placeModal" class="modal">
    <div class="modal-content" id="modalContent">
        <!-- modal will be injected by JS -->
    </div>
</div>

<!-- List of Locations -->
<div class="locations-section" id="locationsSection">
  <div class="locs-header">
    <span class="locs-pin" aria-hidden="true">
      <svg viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false">
        <defs>
          <linearGradient id="locGrad" x1="0" y1="0" x2="0" y2="1">
            <stop offset="0%" stop-color="var(--brand-600)"/>
            <stop offset="100%" stop-color="var(--brand-700)"/>
          </linearGradient>
        </defs>
        <!-- Outer marker -->
        <path d="M12 2c-4.08 0-7 2.98-7 6.91 0 3.32 2.49 6.37 4.26 8.6 1.03 1.28 2.06 2.37 2.62 2.95.2.21.54.21.74 0 .56-.58 1.59-1.67 2.62-2.95C16.51 15.28 19 12.23 19 8.91 19 4.98 16.08 2 12 2z" fill="url(#locGrad)"/>
        <!-- Inner circle -->
        <circle cx="12" cy="9" r="2.8" fill="#ffffff"/>
        <!-- Subtle stroke -->
        <path d="M12 2c-4.08 0-7 2.98-7 6.91 0 3.32 2.49 6.37 4.26 8.6 1.03 1.28 2.06 2.37 2.62 2.95.2.21.54.21.74 0 .56-.58 1.59-1.67 2.62-2.95C16.51 15.28 19 12.23 19 8.91 19 4.98 16.08 2 12 2z" fill="none" stroke="var(--brand-800)" stroke-opacity=".35"/>
      </svg>
    </span>
    <h2 class="locs-title">List of Locations</h2>
  </div>
    <div class="sorting-bar fancy-sort">
        <div class="sort-row">
            <span class="sort-label">Sort / Filter :</span>
            <select id="sortOptions" class="sort-select" onchange="updateSorting()">
                <option value="most_recent">Most Recent</option>
                <option value="recent">Recent</option>
                <option value="landmark">Landmarks & Parks</option>
                <option value="food">Foods & Tambay Spots</option>
                <option value="arts">Arts & Culture</option>
                <option value="mall">Malls & Entertainment</option>
        <option value="favorites">Favorites Only</option>
            </select>
        </div>
        <div class="showing-row">
            <span class="showing-key">Showing</span>
            <span class="sep">:</span>
            <div class="showing-value" id="showingLabel">Most Recent Places</div>
        </div>
    </div>
    <div class="places" id="placesList"></div>
</div>

<!-- Leaflet JS -->
<script src="https://unpkg.com/leaflet/dist/leaflet.js"></script>
<script src="https://unpkg.com/@turf/turf/turf.min.js"></script> 

<script>
let map = L.map('map').setView([14.6760, 121.0437], 12);
L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    attribution: '© OpenStreetMap contributors'
}).addTo(map);

let qcArea = null; 
let qcBoundary = null; 

fetch("https://nominatim.openstreetmap.org/search.php?q=Quezon+City&polygon_geojson=1&format=json")
  .then(res => res.json())
  .then(data => {
    let geo = data[0].geojson;

    qcBoundary = L.geoJSON(geo, { style: { color: "red", weight: 3, fill: false } }).addTo(map);
    let bounds = qcBoundary.getBounds();
    map.fitBounds(bounds);

    // Restrict map view strictly to QC boundary
    map.setMaxBounds(bounds);
    map.options.minZoom = map.getBoundsZoom(bounds);
    map.options.maxZoom = 18;
    map.setZoom(map.options.minZoom); // Always start at minZoom
    map.options.maxBoundsViscosity = 1.0; // Prevent dragging outside
    map.options.worldCopyJump = false; // Prevent world wrapping

    qcArea = turf.polygon(geo.coordinates);

    // Map click
    map.on("click", function (e) {
        let point = turf.point([e.latlng.lng, e.latlng.lat]);
        if (turf.booleanPointInPolygon(point, qcArea)) {
            document.getElementById("lat").value = e.latlng.lat.toFixed(6);
            document.getElementById("lng").value = e.latlng.lng.toFixed(6);
            fetch(`https://nominatim.openstreetmap.org/reverse?lat=${e.latlng.lat}&lon=${e.latlng.lng}&format=json`)
            .then(res => res.json())
            .then(data => {
                let road = data.address.road || data.address.pedestrian || data.address.footway || "";
                document.getElementById("street").value = road;
            });
        } else {
            alert("❌ You can only add locations inside Quezon City.");
        }
    });
});

let markers = [];
let allLocations = <?php echo json_encode($locations); ?>;
// Persist favorites in localStorage (by id)
const FAVORITES_KEY = 'journeo_favorites_v1';
function getFavorites(){
  try { return JSON.parse(localStorage.getItem(FAVORITES_KEY)) || []; } catch { return []; }
}
function setFavorites(arr){ localStorage.setItem(FAVORITES_KEY, JSON.stringify(arr)); }
function isFav(id){ return getFavorites().includes(String(id)); }
function toggleFav(id){
  const idStr = String(id);
  const favs = getFavorites();
  const idx = favs.indexOf(idStr);
  if(idx>=0) favs.splice(idx,1); else favs.push(idStr);
  setFavorites(favs);
}

function renderPlaces(list) {
    let container = document.getElementById("placesList");
    container.innerHTML = "";
    if (list.length === 0) { container.innerHTML = "<p>No locations available.</p>"; return; }
    list.forEach(loc => {
        // sanitize fields minimally for templates
        const name = (loc.name || "Unnamed place").replace(/"/g, '&quot;');
        // hide N/A in address
        const rawStreet = (loc.street || "").toString().trim();
        const hasStreet = rawStreet && rawStreet.toLowerCase() !== 'n/a';
        const address = hasStreet ? `${rawStreet.replace(/"/g, '&quot;')}, Quezon City, Philippines` : 'Quezon City, Philippines';
        // title-case the category
        const catRaw = (loc.category || "Uncategorized").replace(/"/g, '&quot;');
        const category = catRaw.charAt(0).toUpperCase() + catRaw.slice(1);
  // Normalize image path: business_photos.photo_path stores filename in uploads/
  const imgSrc = (loc.photo && String(loc.photo).trim() !== '') ? `uploads/${String(loc.photo).replace(/^uploads\//,'')}` : "https://via.placeholder.com/600x400?text=No+Image";

  const photos = Array.isArray(loc.photos) ? loc.photos : (loc.photo ? [loc.photo] : []);
  const firstImg = photos.length ? `uploads/${String(photos[0]).replace(/^uploads\//,'')}` : imgSrc;
  container.innerHTML += `
  <div class="card" data-card-id="${loc.id}" data-photo-index="0">
      <div class="card-visual">
        <img class="card-img" src="${firstImg}" alt="${name}">
        ${photos.length > 1 ? `
        <button class="carousel-btn prev" data-id="${loc.id}" aria-label="Previous image">&#10094;</button>
        <button class="carousel-btn next" data-id="${loc.id}" aria-label="Next image">&#10095;</button>
        <div class="carousel-dots" data-id="${loc.id}">
          ${photos.map((_, i) => `<span class="dot ${i===0?'active':''}" data-id="${loc.id}" data-idx="${i}"></span>`).join('')}
        </div>
        ` : ''}
        <button class="favorite-icon" data-id="${loc.id}" title="Favorite" aria-pressed="${isFav(loc.id)}">&#9829;</button>
      </div>
      <div class="card-content">
        <h3 title="${name}">${name}</h3>
        <p class="address" title="${address}">${address}</p>
        <p class="category" title="Category: ${category}">Category: ${category}</p>
        <div class="spacer"></div>
        <button class="see-more-btn" data-id="${loc.id}">See more</button>
      </div>
    </div>`;
    });

    // Ensure handler finds the place and opens the modal
    document.querySelectorAll('.see-more-btn').forEach(btn => {
        btn.onclick = function(event) {
            event.stopPropagation();
            const id = btn.getAttribute('data-id');
            const place = list.find(l => String(l.id) === String(id)) || allLocations.find(l => String(l.id) === String(id));
            if (place) showPlaceInfo(place);
        };
    });

  // Apply 3D effect after cards are rendered
  initCard3D();

  // Bind favorite toggles
  document.querySelectorAll('.favorite-icon').forEach(btn=>{
    const id = btn.getAttribute('data-id');
    const fav = isFav(id);
    btn.classList.toggle('is-fav', fav);
    btn.setAttribute('aria-pressed', fav);
    btn.onclick = (e)=>{
      e.stopPropagation();
      toggleFav(id);
      const nowFav = isFav(id);
      btn.classList.toggle('is-fav', nowFav);
      btn.setAttribute('aria-pressed', nowFav);
      // If currently filtering favorites, re-render to update list
      const sel = document.getElementById('sortOptions');
      if (sel && sel.value === 'favorites') {
        updateSorting();
      }
    };
  });

  // Bind carousel controls
  document.querySelectorAll('.carousel-btn.prev').forEach(btn => {
    btn.onclick = e => { e.stopPropagation(); cycleCardImage(btn.getAttribute('data-id'), -1); };
  });
  document.querySelectorAll('.carousel-btn.next').forEach(btn => {
    btn.onclick = e => { e.stopPropagation(); cycleCardImage(btn.getAttribute('data-id'), 1); };
  });
  document.querySelectorAll('.carousel-dots .dot').forEach(dot => {
    dot.onclick = e => {
      e.stopPropagation();
      const id = dot.getAttribute('data-id');
      const idx = parseInt(dot.getAttribute('data-idx')) || 0;
      setCardImageIndex(id, idx);
    };
  });
}

// Helpers to control per-card carousel
function getPhotosFor(id){
  const place = allLocations.find(l => String(l.id) === String(id));
  if (!place) return [];
  const arr = Array.isArray(place.photos) ? place.photos : (place.photo ? [place.photo] : []);
  return arr.map(p => `uploads/${String(p).replace(/^uploads\//,'')}`);
}
function setCardImageIndex(id, newIdx){
  const card = document.querySelector(`.card[data-card-id="${id}"]`);
  if (!card) return;
  const photos = getPhotosFor(id);
  if (!photos.length) return;
  const idx = ((newIdx % photos.length) + photos.length) % photos.length;
  const img = card.querySelector('img.card-img');
  if (img) img.src = photos[idx];
  card.setAttribute('data-photo-index', String(idx));
  // update dots
  card.querySelectorAll('.carousel-dots .dot').forEach((d, i) => d.classList.toggle('active', i===idx));
}
function cycleCardImage(id, delta){
  const card = document.querySelector(`.card[data-card-id="${id}"]`);
  if (!card) return;
  const photos = getPhotosFor(id);
  if (!photos.length) return;
  const cur = parseInt(card.getAttribute('data-photo-index') || '0');
  setCardImageIndex(id, cur + delta);
}

function populatePlaceInfo(loc) {
    // Show info in the side panel instead of modal
    const infoBox = document.getElementById("placeInfo");
    infoBox.innerHTML = `
        <strong>Name:</strong> ${loc.name}<br>
        <strong>Street:</strong> ${loc.street}<br>
        <strong>Category:</strong> ${loc.category}<br>
        <strong>Description:</strong> ${loc.description || 'No description'}<br>
        <strong>Latitude:</strong> ${loc.latitude}<br>
        <strong>Longitude:</strong> ${loc.longitude}
    `;

    // Populate the form fields
    document.querySelector('input[name="name"]').value = loc.name || "";
    document.querySelector('input[name="street"]').value = loc.street || "";
    document.querySelector('select[name="category"]').value = loc.category || "landmark";
    document.querySelector('textarea[name="description"]').value = loc.description || "";
    document.querySelector('input[name="latitude"]').value = loc.latitude || "";
    document.querySelector('input[name="longitude"]').value = loc.longitude || "";

    // Zoom to marker location
    map.setView([loc.latitude, loc.longitude], 16);
}


function closeModal() {
    const m = document.getElementById("placeModal");
    if (m) m.style.display = "none";
}

document.getElementById('placeModal').addEventListener('mousedown', function(e){
    const content = document.getElementById('modalContent');
    if (content && !content.contains(e.target)) closeModal();
});

function loadMarkers(category = "all") {
    markers.forEach(m => map.removeLayer(m));
    markers = [];
  allLocations.forEach(loc => {
        if (category !== "all" && loc.category !== category) return;
    // Only plot markers that have valid latitude/longitude
    if (!loc.latitude || !loc.longitude) return;
    let marker = L.marker([loc.latitude, loc.longitude]).addTo(map);
        marker.on("click", () => populatePlaceInfo(loc));

        markers.push(marker);
    });
}

function renderPlaces(list) {
    let container = document.getElementById("placesList");
    container.innerHTML = "";
    if (list.length === 0) { container.innerHTML = "<p>No locations available.</p>"; return; }
    list.forEach(loc => {
        // sanitize fields minimally for templates
        const name = (loc.name || "Unnamed place").replace(/"/g, '&quot;');
        // hide N/A in address
        const rawStreet = (loc.street || "").toString().trim();
        const hasStreet = rawStreet && rawStreet.toLowerCase() !== 'n/a';
        const address = hasStreet ? `${rawStreet.replace(/"/g, '&quot;')}, Quezon City, Philippines` : 'Quezon City, Philippines';
        // title-case the category
        const catRaw = (loc.category || "Uncategorized").replace(/"/g, '&quot;');
        const category = catRaw.charAt(0).toUpperCase() + catRaw.slice(1);
  const imgSrc = (loc.photo && String(loc.photo).trim() !== '') ? `uploads/${String(loc.photo).replace(/^uploads\//,'')}` : "https://via.placeholder.com/600x400?text=No+Image";

  container.innerHTML += `
  <div class="card">
            <div class="card-visual">
            
                <img src="${imgSrc}" alt="${name}">
        <button class="favorite-icon" data-id="${loc.id}" title="Favorite" aria-pressed="${isFav(loc.id)}">&#9829;</button>
            </div>
            <div class="card-content">
                <h3 title="${name}">${name}</h3>
                <p class="address" title="${address}">${address}</p>
                <p class="category" title="Category: ${category}">Category: ${category}</p>
                <div class="spacer"></div>
                <button class="see-more-btn" data-id="${loc.id}">See more</button>
            </div>
        </div>`;
    });

    // Ensure handler finds the place and opens the modal
    document.querySelectorAll('.see-more-btn').forEach(btn => {
        btn.onclick = function(event) {
            event.stopPropagation();
            const id = btn.getAttribute('data-id');
            const place = list.find(l => String(l.id) === String(id)) || allLocations.find(l => String(l.id) === String(id));
            if (place) showPlaceInfo(place);
        };
    });
    
  // Apply 3D effect after cards are rendered (duplicate render function path)
  initCard3D();

  // Bind favorite toggles (duplicate path)
  document.querySelectorAll('.favorite-icon').forEach(btn=>{
    const id = btn.getAttribute('data-id');
    const fav = isFav(id);
    btn.classList.toggle('is-fav', fav);
    btn.setAttribute('aria-pressed', fav);
    btn.onclick = (e)=>{
      e.stopPropagation();
      toggleFav(id);
      const nowFav = isFav(id);
      btn.classList.toggle('is-fav', nowFav);
      btn.setAttribute('aria-pressed', nowFav);
      const sel = document.getElementById('sortOptions');
      if (sel && sel.value === 'favorites') {
        updateSorting();
      }
    };
  });
}

function showPlaceInfo(loc) {
  const photos = Array.isArray(loc.photos) ? loc.photos : (loc.photo ? [loc.photo] : []);
  const img = photos.length ? `uploads/${String(photos[0]).replace(/^uploads\//,'')}` : 'https://via.placeholder.com/1200x800?text=No+Image';
  const name = loc.name || 'Untitled';
  const street = loc.street || 'N/A';
  const category = loc.category || 'Info';
  const desc = loc.description || '';
  const contact = loc.contact || '';
  const handler = (loc.first_name ? loc.first_name : '') + (loc.last_name ? (' ' + loc.last_name) : '');
  const lat = loc.latitude || '';
  const lng = loc.longitude || '';

  const modal = document.getElementById("placeModal");
  const content = document.getElementById("modalContent");
  if (!modal || !content) return;

  content.innerHTML = `
    <div class="modal-hero">
      <img src="${img}" alt="${name}">
      <span class="modal-badge">${category.charAt(0).toUpperCase() + category.slice(1)}</span>
      <button class="close-modal" onclick="closeModal()" aria-label="Close">&times;</button>
    </div>
    <div class="modal-body">
      <div class="modal-title">${name}</div>
      
      <div class="modal-info-row"><strong>Address:</strong> ${street}</div>
      ${contact ? `<div class="modal-info-row"><strong>Contact:</strong> ${contact}</div>` : ''}
      ${handler.trim() ? `<div class="modal-info-row"><strong>Owner:</strong> ${handler}</div>` : ''}
      ${desc ? `<div class="modal-info-row"><strong>Description:</strong> ${desc}</div>` : ''}
      <div class="modal-info-row"><strong>Latitude:</strong> ${lat} &nbsp; <strong>Longitude:</strong> ${lng}</div>
    </div>
  `;
  modal.style.display = "block";
}

function updateSorting() {
    let option = document.getElementById("sortOptions").value;
    let showingText = "";
    let sorted = [...allLocations];
    switch(option) {
        case "recent":
            sorted.sort((a,b) => new Date(a.created_at) - new Date(b.created_at));
            showingText = "Recent Places";
            break;
        case "most_recent":
            sorted.sort((a,b) => new Date(b.created_at) - new Date(a.created_at));
            showingText = "Most Recent Places";
            break;
        case "landmark":
            sorted = sorted.filter(l => l.category==="landmark");
            showingText = "Landmarks & Parks";
            break;
        case "food":
            sorted = sorted.filter(l => l.category==="food");
            showingText = "Foods & Tambay Spots";
            break;
        case "arts":
            sorted = sorted.filter(l => l.category==="arts");
            showingText = "Arts & Culture";
            break;
        case "mall":
            sorted = sorted.filter(l => l.category==="mall");
            showingText = "Malls & Entertainment";
            break;
        case "favorites":
            {
              const favs = new Set(getFavorites());
              sorted = sorted.filter(l => favs.has(String(l.id)));
              showingText = "Favorites";
            }
            break;
    }
    // only the value; the "SHOWING :" label is static in markup/CSS
    document.getElementById("showingLabel").innerText = showingText;
    renderPlaces(sorted);

    // Keep markers for date sorts; filter only on category sorts
    const categoryOptions = ["landmark","food","arts","mall"];
    loadMarkers(categoryOptions.includes(option) ? option : "all");
}

// Helper: Filter by category in map controls
function filterByCategory() {
    const cat = document.getElementById("categoryFilter").value;
    loadMarkers(cat);
    const filtered = cat === "all" ? allLocations : allLocations.filter(l => l.category === cat);
    renderPlaces(filtered);
    document.getElementById("showingLabel").innerText =
        cat === "all" ? "All Places" : `${cat.charAt(0).toUpperCase() + cat.slice(1)} Places`;
}

// Search by place name
function searchPlace() {
    const q = document.getElementById("searchBox").value.toLowerCase().trim();
    const filtered = allLocations.filter(l => l.name.toLowerCase().includes(q));
    renderPlaces(filtered);
    loadMarkers();
}

// Search by street
function searchStreet() {
    const q = document.getElementById("searchStreetBox").value.toLowerCase().trim();
    const filtered = allLocations.filter(l => l.street && l.street.toLowerCase().includes(q));
    renderPlaces(filtered);
    loadMarkers();
}

// Reset map and reload all places
function resetMap() {
    // Left controls
    const searchBox = document.getElementById("searchBox");
    const searchStreetBox = document.getElementById("searchStreetBox");
    const categoryFilter = document.getElementById("categoryFilter");
    const sortSel = document.getElementById("sortOptions");
    if (searchBox) searchBox.value = "";
    if (searchStreetBox) searchStreetBox.value = "";
    if (categoryFilter) categoryFilter.value = "all";
    if (sortSel) sortSel.value = "most_recent";

    // Right panel form fields
    const form = document.querySelector('.add-panel form');
    if (form) {
        form.reset();
        const lat = form.querySelector('#lat'); if (lat) lat.value = "";
        const lng = form.querySelector('#lng'); if (lng) lng.value = "";
        const file = form.querySelector('input[type="file"]'); if (file) file.value = "";
    }

    // Info panel
    const infoBox = document.getElementById("placeInfo");
    if (infoBox) infoBox.innerHTML = "ℹ️ Click a marker or check a place to see details here.";

    // Close modal if open
    const modal = document.getElementById("placeModal");
    if (modal) modal.style.display = "none";

    // Apply default sorting (keeps all markers via updateSorting)
    updateSorting();
    if (qcBoundary) map.fitBounds(qcBoundary.getBounds());
}

// Initialize page
renderPlaces(allLocations);
loadMarkers("all");

// Sidebar quick link: Favorites
document.getElementById('navFavorites')?.addEventListener('click', (e) => {
  e.preventDefault();
  const sel = document.getElementById('sortOptions');
  if (sel) { sel.value = 'favorites'; updateSorting(); }
  // jump to locations section
  document.getElementById('locationsSection')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
});

// ========== 3D Tilt/Parallax logic ==========
function initCard3D() {
  const cards = document.querySelectorAll('.card');
  cards.forEach(card => {
    // Clear existing handlers if re-rendered
    card.onmouseenter = null;
    card.onmousemove = null;
    card.onmouseleave = null;

    const img = card.querySelector('.card-visual img');
    const content = card.querySelector('.card-content');

    const setDepth = (imgZ = 18, contentZ = 10) => {
      if (img) img.style.setProperty('--dz-img', imgZ + 'px');
      if (content) content.style.setProperty('--dz-content', contentZ + 'px');
    };

    const reset = () => {
      card.style.removeProperty('--rx');
      card.style.removeProperty('--ry');
      setDepth(0, 0);
    };

    card.addEventListener('mouseenter', () => {
      setDepth(18, 10);
    });

    card.addEventListener('mousemove', (e) => {
      const rect = card.getBoundingClientRect();
      const cx = rect.left + rect.width / 2;
      const cy = rect.top + rect.height / 2;
      const dx = (e.clientX - cx) / (rect.width / 2);
      const dy = (e.clientY - cy) / (rect.height / 2);

      const maxTilt = 8; // degrees
      const rx = (-dy * maxTilt).toFixed(2) + 'deg';
      const ry = (dx * maxTilt).toFixed(2) + 'deg';
      card.style.setProperty('--rx', rx);
      card.style.setProperty('--ry', ry);
    });

    card.addEventListener('mouseleave', () => {
      reset();
    });
  });
}
</script>
</body>
</html>

