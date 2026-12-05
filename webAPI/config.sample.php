<?php
// Configuration for MagnusBilling API
// Copy this file to config.php and fill in your actual credentials

define('MAGNUS_API_KEY', 'YOUR_API_KEY');
define('MAGNUS_API_SECRET', 'YOUR_API_SECRET');
define('MAGNUS_BASE_URL', 'https://sinitpower.de/mbilling');

define('PAYPAL_NAME', 'sinitpower@gmail.com');


// Pending PayPal refill requests (manual_refill) are appended here as JSON lines. The directory must be
// writable by the web server and outside the web root.
define('REFILL_REQUEST_LOG', '/var/lib/sinitphone/refill-requests.log');
// Optional: also e-mail each refill request to this address (leave empty to disable).
define('ADMIN_EMAIL', '');
