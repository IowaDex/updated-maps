<?php 
  include 'db_connect.php'; 
  // Optional theme like homepage.php: index.php?theme=gold
  $theme = $_GET['theme'] ?? '';
  $themeClass = ($theme === 'gold') ? 'theme-gold' : '';
  // Resolve local legend icons similar to homepage.php
  if (!function_exists('jl_icon_first_existing')) {
    function jl_icon_first_existing($files) {
      foreach ($files as $f) {
        if (file_exists(__DIR__ . "/uploads/$f")) return "uploads/$f";
      }
      return "uploads/landmarks.png"; // fallback
    }
  }
  // Marker icons (colored)
  $JL_MARKERS = [
    'landmark' => jl_icon_first_existing(['landmarks.png','landmark.png']),
    'food'     => jl_icon_first_existing(['food.png']),
    'arts'     => jl_icon_first_existing(['arts.png']),
    'mall'     => jl_icon_first_existing(['mall.png']),
  ];
  // Legend icons (prefer black variants)
  $JL_LEGENDS = [
    'landmark' => jl_icon_first_existing(['landmark-black.png','landmarks-black.png','landmarks.png','landmark.png']),
    'food'     => jl_icon_first_existing(['food-black.png','food.png']),
    'arts'     => jl_icon_first_existing(['arts-black.png','arts.png']),
    'mall'     => jl_icon_first_existing(['mall-black.png','mall.png']),
  ];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Journeolink • Map</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;600;700;800;900&display=swap" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;700;800;900&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="https://unpkg.com/leaflet/dist/leaflet.css" />
  <link rel="stylesheet" href="https://unpkg.com/leaflet-routing-machine/dist/leaflet-routing-machine.css" />
  <style>
    *,*::before,*::after{ box-sizing:border-box }
    :root{ --brand-600:#4B5E3A; --brand-700:#3F4F31; --brand-800:#323F27; --brand-100:#E7EDE0; --maxw:1200px; --topbar-h:64px; }
    .theme-gold{ --brand-600:#B88900; --brand-700:#9A7300; --brand-800:#6D5200; --brand-100:#FFF4C2; }
    html,body{ margin:0; padding:0; background:#f6f7f8; color:#111; font-family:'Poppins',system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif }
  a{ color:inherit; text-decoration:none }
  a.brand{ text-decoration:none }

    /* Topbar borrowed from homepage */
    .topbar{ position:sticky; top:0; z-index:20; background:#fff; border-bottom:1px solid #ececec }
    .topbar-inner{ max-width:var(--maxw); margin:0 auto; display:flex; align-items:center; justify-content:space-between; padding:10px 16px }
  .brand{ display:flex; align-items:center; gap:12px; font-weight:900; color:#1a1a1a }
  .brand img{ width:44px; height:44px; border-radius:50%; object-fit:cover }
  .brand span{ font-size:22px; line-height:1; letter-spacing:.3px }
  .theme-gold .brand img{ box-shadow:0 0 0 3px var(--brand-100), 0 0 0 6px var(--brand-700) }
  /* right-links removed per request */

    /* Layout */
    .page{ max-width:var(--maxw); margin:0 auto; padding:12px 16px 16px }
  .page-title{ margin:10px 2px 8px; font-weight:900; color:var(--brand-800); text-shadow:0 3px 0 rgba(0,0,0,.08), 0 6px 14px rgba(0,0,0,.08) }
    .container{ display:flex; flex-direction:row; gap:12px; height:calc(100vh - var(--topbar-h) - 84px) }
  #info-panel{ width:36%; min-width:280px; max-width:420px; background:var(--brand-100); border:1px solid #dfe7d7; padding:14px; box-sizing:border-box; overflow:auto; border-radius:14px; box-shadow:0 8px 24px rgba(0,0,0,.06) }
    #map{ flex:1; height:100%; min-height:420px; background:#eef2f7; border:1px solid #e2e8f0; border-radius:14px; overflow:hidden; box-shadow:0 8px 24px rgba(0,0,0,.04) }

  .section-title{ margin:12px 0 8px; font-size:14px; font-weight:900; color:var(--brand-800); text-transform:uppercase; letter-spacing:.6px; border-bottom:1px solid var(--brand-100); padding-bottom:4px; text-shadow:0 1px 0 rgba(0,0,0,.08) }
  label{ font-size:13px; color:var(--brand-800); font-weight:800; display:block; margin-bottom:6px }

  .pill{ border:1px solid #e2e8f0; background:#e8ebf0; border-radius:999px; padding:10px 14px; font-size:14px; font-weight:800; box-shadow: inset 0 -2px 6px rgba(0,0,0,.04), inset 0 2px 6px rgba(255,255,255,.5) }
  .pill:focus{ outline:none; border-color:var(--brand-700); box-shadow:0 0 0 2px rgba(75,94,58,.18), inset 0 -2px 6px rgba(0,0,0,.04), inset 0 2px 6px rgba(255,255,255,.5) }
  /* Uppercase, bold placeholders like the admin design */
  input.pill::placeholder, textarea.pill::placeholder{ text-transform:uppercase; letter-spacing:.6px; color:#9aa1a8; font-weight:800 }
    /* Category select in dark green pill style */
    #categoryFilter.pill{
      background:var(--brand-700);
      color:#fff;
      border-color:var(--brand-700);
      appearance:none; -webkit-appearance:none; -moz-appearance:none;
      font-size:13px;
      padding:8px 36px 8px 14px; /* smaller height like admin */
      border-radius:20px;
      background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='16' height='16' viewBox='0 0 24 24' fill='none'%3E%3Cpath d='M6 9l6 6 6-6' stroke='%23ffffff' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E");
      background-repeat:no-repeat; background-position: right 12px center; background-size:16px;
    }
    #categoryFilter.pill:focus{ background:var(--brand-800); border-color:var(--brand-800); color:#fff }
    /* Dropdown options palette */
    #categoryFilter.pill option, #categoryFilter.pill optgroup{ background-color:var(--brand-700); color:#fff }
    /* Hide default arrow in legacy browsers */
    select#categoryFilter.pill::-ms-expand{ display:none }
    .inline{ display:inline-flex; align-items:center; gap:8px }
    #searchInput{ width:65%; }

  .btn{ border:none; cursor:pointer; font-weight:900; border-radius:14px; padding:10px 16px; box-shadow:0 6px 14px rgba(0,0,0,.08); text-transform:uppercase; letter-spacing:.6px }
  .btn.brand{ background:var(--brand-700); color:#fff }
  .btn.brand:hover{ background:var(--brand-800) }
    .btn.ghost{ background:transparent; color:var(--brand-700) }
    .btn.ghost:hover{ text-decoration:underline; color:var(--brand-800) }
  .btn.reset{ background:var(--brand-700); color:#fff }
  .btn.reset:hover{ background:var(--brand-800) }

    #searchResults ul, #selected-places-list ul{ list-style:none; padding:0; margin:5px 0 } 
  #searchResults .result-list{ display:flex; flex-direction:column; gap:8px; margin-top:8px }
  #searchResults .result-item{ display:flex; align-items:center; justify-content:space-between; gap:10px; padding:8px 10px; background:#fff; border:1px solid #e2e8f0; border-radius:12px; box-shadow:0 4px 10px rgba(0,0,0,.04) }
  #searchResults .result-meta{ color:#64748b; font-weight:700 }
  #searchResults .result-name{ font-weight:900; color:#1f2937 }
  .btn.sm{ padding:6px 12px; border-radius:12px; font-size:12px }
    #selected-places-list li{ margin-bottom:8px; background:#f8fafc; padding:6px 10px; border-radius:10px; display:flex; justify-content:space-between; align-items:center; border:1px solid #e2e8f0 }

  #place-details{ background:#f8fafc; border-radius:14px; padding:12px; margin-top:8px; border:1px solid #e2e8f0; box-shadow: inset 0 1px 4px rgba(0,0,0,0.05) }
    #place-details h3{ margin:0 0 6px; color:#1f2937; font-weight:900 }
    #place-details span{ font-size:12px; color:#64748b }

  .book-btn{ display:block; width:100%; margin-top:10px; margin-right:0; padding:10px 16px; border:none; border-radius:12px; font-weight:900; cursor:pointer }
    .book-driver{ background:var(--brand-700); color:#fff }
    .book-driver:hover{ background:var(--brand-800) }
    .rent-car{ background:#f59e0b; color:#111 }
    .rent-car:hover{ background:#d97706 }

    .stops-control,.legend{ background:#fff; border:1px solid #e2e8f0; padding:12px 16px; border-radius:14px; font-size:14px; box-shadow:0 6px 18px rgba(0,0,0,.08); min-width:230px; width:260px; margin-top:10px }
    .stops-control b,.legend-title{ font-size:15px; color:#1f2937; font-weight:900; margin-bottom:8px; display:block }
    .stops-list,.legend-list{ list-style:none; padding:0; margin:0 }
    .stops-list li,.legend-list li{ margin-bottom:8px; display:flex; justify-content:space-between; font-size:13px }
    .legend-list li{ justify-content:flex-start; align-items:center }
    .legend-list img{ width:22px; height:22px; margin-right:8px; border-radius:4px; border:1px solid #eaeaea; background:#fff }

    @media (max-width: 900px){
      .container{ flex-direction:column; height:auto }
      #info-panel{ width:100%; max-width:none; min-width:0 }
      #map{ width:100%; height:420px }
    }
  </style>
</head>
<body class="<?php echo htmlspecialchars($themeClass, ENT_QUOTES); ?>">

  <!-- Top bar -->
  <div class="topbar">
    <div class="topbar-inner">
      <a class="brand" href="homepage.php">
        <img src="uploads/Logo.png" alt="Logo" />
        <span>Journeolink</span>
      </a>
    </div>
  </div>

  <div class="page">
    <h2 class="page-title">Quezon City Multi-stop Travel Map</h2>
    <div class="container">
      <div id="info-panel">
        <div class="inline" style="gap:10px; flex-wrap:wrap; margin-bottom:8px">
          <button class="btn reset" id="resetBtn">Reset Map</button>
        </div>

        <div class="section-title">Filter</div>
        <label for="categoryFilter">Category</label>
        <select id="categoryFilter" class="pill">
          <option value="">All</option>
          <option value="landmark">landmarks and parks</option>
          <option value="food">Foods and Tambay Spots</option>
          <option value="arts">Arts &amp; Culture</option>
          <option value="mall">Malls and Entertainment</option>
        </select>

        <div class="section-title">Search</div>
        <div class="inline" style="gap:8px; flex-wrap:wrap">
          <input type="text" id="searchInput" class="pill" placeholder="Search for a place.">
          <button id="searchBtn" class="btn brand">Search</button>
        </div>
        <div id="searchResults"></div>

        <div class="section-title">Selected Places</div>
        <div id="selected-places-list"><p>No places selected yet.</p></div>

        <div class="section-title">Place Info</div>
        <div id="place-details"><p>Click a marker to see details here.</p></div>
      </div>

      <div id="map"></div>
    </div>
  </div>

  <script src="https://unpkg.com/leaflet/dist/leaflet.js"></script>
  <script src="https://unpkg.com/leaflet-routing-machine/dist/leaflet-routing-machine.js"></script>
  <script src="https://unpkg.com/@turf/turf/turf.min.js"></script>

  <script>
  var map = L.map('map').setView([14.6760, 121.0437], 13);
  L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { 
    attribution: '© OpenStreetMap contributors' 
  }).addTo(map);

  var startPoint = null, routingControl = null, selectedWaypoints = [], locationMarkers = [];

  // Legend icons (black) and marker icons (colored) from local uploads
  var LEGEND_ICONS = {
    landmark: "<?php echo htmlspecialchars($JL_LEGENDS['landmark'], ENT_QUOTES); ?>",
    food: "<?php echo htmlspecialchars($JL_LEGENDS['food'], ENT_QUOTES); ?>",
    arts: "<?php echo htmlspecialchars($JL_LEGENDS['arts'], ENT_QUOTES); ?>",
    mall: "<?php echo htmlspecialchars($JL_LEGENDS['mall'], ENT_QUOTES); ?>"
  };
  var MARKER_ICONS = {
    landmark: "<?php echo htmlspecialchars($JL_MARKERS['landmark'], ENT_QUOTES); ?>",
    food: "<?php echo htmlspecialchars($JL_MARKERS['food'], ENT_QUOTES); ?>",
    arts: "<?php echo htmlspecialchars($JL_MARKERS['arts'], ENT_QUOTES); ?>",
    mall: "<?php echo htmlspecialchars($JL_MARKERS['mall'], ENT_QUOTES); ?>"
  };

  // Custom icons (now using black variants to match legend)
  var icons = {
    tourist: L.icon({iconUrl: LEGEND_ICONS.landmark, iconSize: [30, 30]}),
    cafe: L.icon({iconUrl: LEGEND_ICONS.food, iconSize: [30, 30]}),
    park: L.icon({iconUrl: LEGEND_ICONS.arts, iconSize: [30, 30]}),
    shopping: L.icon({iconUrl: LEGEND_ICONS.mall, iconSize: [30, 30]}),
    user: L.icon({iconUrl: 'https://cdn-icons-png.flaticon.com/512/64/64113.png', iconSize: [30, 30]})
  };
  function iconForCategory(cat){
    switch(String(cat||'').toLowerCase()){
      case 'landmark': return icons.tourist;
      case 'food': return icons.cafe;
      case 'arts': return icons.park; // palette-like icon; reuse park icon as placeholder
      case 'mall': return icons.shopping;
      default: return icons.tourist;
    }
  }
  function labelForCategory(cat){
    switch(String(cat||'').toLowerCase()){
      case 'landmark': return 'Landmarks and Parks'; 
      case 'food': return 'Foods and Tambay Spots';
      case 'arts': return 'Arts & Culture';
      case 'mall': return 'Malls and Entertainment';
      default: return 'Uncategorized';
    }
  }

  // Stops panel
  var stopsControl = L.control({position: 'topright'});
  stopsControl.onAdd = function(map) {
    this._div = L.DomUtil.create('div', 'stops-control'); 
    this.update();
    return this._div;
  };
  stopsControl.update = function(legs) {
    if (!selectedWaypoints.length || selectedWaypoints.length === 1) {
      this._div.innerHTML = "<b>Stops:</b><br><span style='color:#888;'>No stops selected yet.</span>"; 
      return;
    }
    var html = "<b>Stops:</b><ul class='stops-list'>"; 
    var cumulativeTime = 0;
    for (var i = 1; i < selectedWaypoints.length; i++) {
      var name = selectedWaypoints[i].markerName || "Unnamed", distance = "", time = "", cumTime = "";
      if (legs && legs[i-1]) {
        distance = (legs[i-1].distance / 1000).toFixed(2) + " km";
        time = Math.round(legs[i-1].time / 60) + " mins";
        cumulativeTime += legs[i-1].time; 
        cumTime = Math.round(cumulativeTime / 60) + " mins total";
      }
      html += `<li><span>${i}. ${name}</span><span>${distance} / ${time} (${cumTime})</span></li>`;
    }
    html += "</ul>"; 
    this._div.innerHTML = html;
  };
  stopsControl.addTo(map);

  // Legend
  var legendControl = L.control({position: 'topleft'});
  legendControl.onAdd = function(map) {
    var div = L.DomUtil.create('div', 'legend');
    div.innerHTML = `
      <span class="legend-title">Legend</span>
      <ul class="legend-list">
        <li><img src="${LEGEND_ICONS.landmark}" alt="Landmarks icon"> Landmarks and Parks</li>
        <li><img src="${LEGEND_ICONS.food}" alt="Food icon"> Foods and Tambay Spots</li>
        <li><img src="${LEGEND_ICONS.arts}" alt="Arts icon"> Arts and Culture</li>
        <li><img src="${LEGEND_ICONS.mall}" alt="Mall icon"> Malls and Entertainment</li>
        <li><img src="https://cdn-icons-png.flaticon.com/512/64/64113.png"> Your Location</li>
      </ul>`;
    return div;
  };
  legendControl.addTo(map);

  // Locations from DB (active business accounts only – same basis as admin.php)
  var locations = <?php
    $sql = "
      SELECT 
        a.id,
        a.business_name AS name,
        a.business_address AS street,
        a.business_type AS category,
        a.business_contact AS description,
        a.latitude,
        a.longitude,
        NULL AS photo,
        a.created_at
      FROM business_accounts a
      WHERE a.is_verified = 1 AND a.latitude IS NOT NULL AND a.longitude IS NOT NULL
      ORDER BY a.created_at DESC
    ";
    $res = $conn->query($sql);
    $data = [];
    if ($res && $res->num_rows > 0) {
      while ($row = $res->fetch_assoc()) { $data[] = $row; }
    }
    echo json_encode($data);
  ?>;

  // Load QC boundary
  fetch("https://nominatim.openstreetmap.org/search.php?q=Quezon+City&polygon_geojson=1&format=json")
    .then(res => res.json()).then(data => {
      let geo = data[0].geojson;
      let qcBoundary = L.geoJSON(geo, { style: { color: "red", weight: 2, fill: false } }).addTo(map);
      map.fitBounds(qcBoundary.getBounds());
      // expose bounds and area globally to constrain map like admin
      window._qcBounds = qcBoundary.getBounds();
      let qcArea = turf.polygon(geo.coordinates);
      window._qcArea = qcArea;

      // Constrain map to Quezon City only
      try {
        var padded = window._qcBounds.pad(0.02); // small padding for nicer drag
        map.setMaxBounds(padded);
        map.options.maxBoundsViscosity = 1.0; // prevent dragging outside
        map.fitBounds(window._qcBounds);
        map.setMinZoom(map.getZoom()); // don't allow zooming out beyond QC
      } catch (e) { console.warn('Bounds constraint failed', e); }

      function addMarkers(filteredLocations) {
        locationMarkers.forEach(obj => map.removeLayer(obj.marker));
        locationMarkers = [];
        filteredLocations.forEach(function(place) {
          var icon = iconForCategory(place.category);
          var point = turf.point([place.longitude, place.latitude]);
          if (!turf.booleanPointInPolygon(point, qcArea)) return;
          
          var marker = L.marker([place.latitude, place.longitude], {icon: icon}).addTo(map)
            .bindPopup(`<b>${place.name}</b><br>${place.description || ''}`);

          // Enhanced place info with two booking buttons
          marker.on('click', function() {
            var detailsDiv = document.getElementById('place-details');
            const streetLine = place.street ? `<div style="margin:6px 0; color:#475569; font-weight:700;">${place.street}</div>` : '';
            const photoBlock = place.photo ? `<div style="margin:8px 0 10px"><img src="uploads/${place.photo}" alt="${place.name}" style="width:100%; max-height:180px; object-fit:cover; border-radius:12px; border:1px solid #e2e8f0"/></div>` : '';
            detailsDiv.innerHTML = `
              <h3>${place.name}</h3>
              <span>${labelForCategory(place.category)}</span>
              ${streetLine}
              ${photoBlock}
              <p>${place.description || ''}</p>
              <button class="book-btn book-driver" onclick="alert('Booking with driver at ${place.name}')">
                🚖 Book with Driver
              </button>
              <button class="book-btn rent-car" onclick="alert('Rent without driver at ${place.name}')">
                🚗 Rent Without Driver
              </button>
            `;

            // Add to route if start point exists
            if (!startPoint) return;
            if (!selectedWaypoints.some(wp => wp.latLng.lat === marker.getLatLng().lat &&
                                            wp.latLng.lng === marker.getLatLng().lng)) {
              selectedWaypoints.splice(1, 0, {
                latLng: marker.getLatLng(), 
                markerName: place.name, 
                marker: marker
              });
              dedupeWaypoints();
              routingControl.setWaypoints(selectedWaypoints.map(wp => wp.latLng));
              updateSelectedPlacesList();
            }
          });
          locationMarkers.push({marker, place});
        });
      }
      
      // Favorites interop (shared with homepage)
      const FAVORITES_KEY = 'journeo_favorites_v1';
      const getFavorites = () => { try{ return JSON.parse(localStorage.getItem(FAVORITES_KEY)) || []; }catch{ return []; } };
      const isFav = (id) => getFavorites().includes(String(id));

      let favFilterActive = false;
      let currentCategory = '';

      function refreshMarkers(){
        let base = locations.slice();
        if (currentCategory) base = base.filter(p => String(p.category) === String(currentCategory));
        if (favFilterActive) base = base.filter(p => isFav(p.id));
        addMarkers(base);
      }
      
      // Initial render
      refreshMarkers();

      // Category filter
      document.getElementById('categoryFilter').addEventListener('change', function() {
        currentCategory = this.value;
        refreshMarkers();
      });

      // Search functionality (by name, description, and street)
      function runSearch(){
        var query = document.getElementById('searchInput').value.trim().toLowerCase();
        var resultsDiv = document.getElementById('searchResults');
        if (!query) { 
          resultsDiv.innerHTML = ""; 
          return; 
        }
        var results = locations.filter(function(place) {
          return place.name.toLowerCase().includes(query) ||
                (place.description && place.description.toLowerCase().includes(query)) ||
                (place.street && place.street.toLowerCase().includes(query)) ||
                (place.category && String(place.category).toLowerCase().includes(query));
        });
        if (results.length === 0) { 
          resultsDiv.innerHTML = "<span style='color:#888;'>No places found.</span>"; 
          return; 
        }
        var html = "<ul class=\"result-list\">";
        results.forEach(function(place) {
          const cat = place.category ? String(place.category) : '';
          html += `<li class="result-item">
            <div class="result-text">
              <span class="result-name">${place.name}</span>
              <span class="result-meta"> (${labelForCategory(cat)}${place.street ? ' • ' + place.street : ''})</span>
            </div>
            <button class="btn brand sm" onclick="zoomToPlace(${place.latitude}, ${place.longitude}, '${place.name.replace(/'/g, "&#39;")}')">Show</button>
          </li>`;
        });
        html += "</ul>"; 
        resultsDiv.innerHTML = html;
      }
      document.getElementById('searchBtn').addEventListener('click', runSearch);
      document.getElementById('searchInput').addEventListener('keydown', function(e){ if(e.key==='Enter'){ e.preventDefault(); runSearch(); }});
      // Favorites-only toggle removed per request

      // Support deep link from homepage: index.php?lat=..&lng=..
      const params = new URLSearchParams(location.search);
      const pLat = parseFloat(params.get('lat'));
      const pLng = parseFloat(params.get('lng'));
      if (!Number.isNaN(pLat) && !Number.isNaN(pLng)){
        // Wait a tick for markers
        setTimeout(()=>{
          let found = null;
          locationMarkers.forEach(obj => {
            const m = obj.marker.getLatLng();
            if (Math.abs(m.lat - pLat) < 1e-8 && Math.abs(m.lng - pLng) < 1e-8){
              found = obj.marker;
            }
          });
          // If deep link is outside QC, keep map focused on QC
          const insideQC = (window._qcArea && turf.booleanPointInPolygon(turf.point([pLng, pLat]), window._qcArea));
          if (found && insideQC){
            map.setView(found.getLatLng(), 16);
            found.openPopup();
          } else if (insideQC) {
            map.setView([pLat, pLng], 16);
          } else {
            if (window._qcBounds) map.fitBounds(window._qcBounds);
          }
        }, 150);
      }
      // Reset functionality (enhanced like admin)
      document.getElementById('resetBtn').addEventListener('click', function() {
        // Clear route except starting point
        for (var i = selectedWaypoints.length - 1; i > 0; i--) {
          selectedWaypoints.splice(i, 1);
        }
        if (routingControl) {
          routingControl.setWaypoints(startPoint ? [startPoint] : []);
        }
        stopsControl.update(); 
        updateSelectedPlacesList();

        // Reset filters and search
        var catSel = document.getElementById('categoryFilter');
        if (catSel){ catSel.value = ''; currentCategory = ''; }
        var searchInput = document.getElementById('searchInput');
        var resultsDiv = document.getElementById('searchResults');
        if (searchInput) searchInput.value = '';
        if (resultsDiv) resultsDiv.innerHTML = '';
        refreshMarkers();

        // Recenter to QC bounds if available
        if (window._qcBounds){ map.fitBounds(window._qcBounds); }

        // Clear details
        document.getElementById('place-details').innerHTML = "<p>Click a marker to see details here.</p>";
      });
    });

  // Route management functions
  function dedupeWaypoints() {
    const seen = {}; 
    selectedWaypoints = selectedWaypoints.filter(wp => {
      const key = wp.latLng.lat + ',' + wp.latLng.lng; 
      if (seen[key]) return false; 
      seen[key] = true; 
      return true;
    });
  }

  function updateSelectedPlacesList() {
    var listDiv = document.getElementById('selected-places-list');
    if (selectedWaypoints.length <= 1) { 
      listDiv.innerHTML = "<p>No places selected yet.</p>"; 
      return; 
    }
    var html = "<ul>";
    for (var i = 1; i < selectedWaypoints.length; i++) {
      var wp = selectedWaypoints[i];
      html += `<li>
        <b>${wp.markerName}</b>
        <button class="btn reset" onclick="removeSelectedPlace(${i})" title="Remove from route">Remove</button>
      </li>`;
    }
    html += "</ul>"; 
    listDiv.innerHTML = html;
  }

  // Global functions for UI interactions
  window.removeSelectedPlace = function(idx) {
    if (idx > 0 && idx < selectedWaypoints.length) {
      selectedWaypoints.splice(idx, 1); 
      routingControl.setWaypoints(selectedWaypoints.map(wp => wp.latLng));
      stopsControl.update(); 
      updateSelectedPlacesList();
    }
  };

  window.zoomToPlace = function(lat, lng, name) {
    map.setView([lat, lng], 15);
    // Highlight the marker
    locationMarkers.forEach(obj => {
      if (obj.place.latitude === lat && obj.place.longitude === lng) {
        obj.marker.openPopup();
      }
    });
  };

  // Reset handled above after QC boundary load

  // User location detection and routing setup
  if (navigator.geolocation) {
    navigator.geolocation.getCurrentPosition(function(position) {
      const uLat = position.coords.latitude;
      const uLng = position.coords.longitude;
      const insideQC = (window._qcArea && turf.booleanPointInPolygon(turf.point([uLng, uLat]), window._qcArea));

      // If user is outside QC, anchor start to QC center
      const startLatLng = insideQC ? L.latLng(uLat, uLng)
                                   : (window._qcBounds ? window._qcBounds.getCenter() : L.latLng(14.6760,121.0437));

      startPoint = startLatLng;
      var startMarker = L.marker(startPoint, {icon: icons.user})
        .addTo(map)
        .bindPopup(`<b>${insideQC ? 'Your Location' : 'Quezon City'}</b>`) 
        .openPopup();

      // Keep map focused on QC if user is outside
      if (insideQC) {
        map.setView(startPoint, 13);
      } else if (window._qcBounds) {
        map.fitBounds(window._qcBounds);
      }

      selectedWaypoints.push({
        latLng: startPoint, 
        markerName: insideQC ? "Your Location" : "Quezon City", 
        marker: startMarker
      });
      
      routingControl = L.Routing.control({
        waypoints: selectedWaypoints.map(wp => wp.latLng), 
        routeWhileDragging: true, 
        addWaypoints: false,
        fitSelectedRoutes: true,
        createMarker: function(i, wp, nWps) { return null; },
        lineOptions: {
          extendToWaypoints: true, 
          missingRouteTolerance: 0.1
        }
      }).addTo(map);
      
      routingControl.on('routesfound', function(e) { 
        stopsControl.update(e.routes[0].legs); 
      });
    }, function(error) {
      console.error("Geolocation error:", error);
      alert("Unable to get your location. Using default QC view.");
      // If geolocation fails, try to ensure focus stays on QC
      if (window._qcBounds) {
        map.fitBounds(window._qcBounds);
        try {
          map.setMinZoom(map.getZoom());
        } catch {}
      }
    });
  }
  </script>
  </body>
  </html>