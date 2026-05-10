<?php
// qr_scanner.php - Redirecting QR Code Scanner
session_start();
require_once 'db.php';

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    header('Location: index.php');
    exit();
}

$user_role = $_SESSION['role'] ?? 'Employee';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>QR Scanner - AssetFlow</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="https://unpkg.com/html5-qrcode" type="text/javascript"></script>
    
    <style>
        :root {
            --bg-color: #f8fafc; --card-bg: #ffffff; --text-primary: #1e293b; --text-secondary: #64748b;
            --border-color: #e2e8f0; --brand-blue: #0ea5e9; --brand-blue-hover: #0284c7;
        }

        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Inter', sans-serif; background: var(--bg-color); color: var(--text-primary); overflow-x: hidden; }
        .dashboard-container { width: 100%; min-height: 100vh; display: flex; }
        .main-content { margin-left: 280px; width: calc(100% - 280px); padding: 2rem; min-height: 100vh; display: flex; flex-direction: column; }

        .header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 2rem; padding-bottom: 1rem; border-bottom: 1px solid var(--border-color); flex-wrap: wrap; gap: 1rem; }
        .page-title h1 { font-size: 1.8rem; font-weight: 700; color: var(--text-primary); display: flex; align-items: center; gap: 0.5rem;}
        .page-title p { color: var(--text-secondary); margin-top: 0.25rem; font-size: 0.95rem; }

        .scanner-wrapper {
            flex: 1;
            display: flex;
            justify-content: center;
            align-items: flex-start;
            padding-top: 1rem;
        }

        .scanner-card {
            background: var(--card-bg);
            border-radius: 1.25rem;
            padding: 2rem;
            border: 1px solid var(--border-color);
            box-shadow: 0 20px 40px -10px rgba(0,0,0,0.08);
            text-align: center;
            width: 100%;
            max-width: 600px;
        }

        .scanner-header {
            margin-bottom: 1.5rem;
            text-align: left;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        
        .scanner-header h2 {
            font-size: 1.3rem;
            font-weight: 700;
            color: var(--text-primary);
            display: flex; align-items: center; gap: 8px;
        }

        /* Overriding HTML5-QRCode Library Default Styles */
        #reader {
            width: 100%;
            border: 2px dashed var(--brand-blue) !important;
            border-radius: 1rem;
            overflow: hidden;
            background: #f0f9ff;
            box-shadow: inset 0 2px 4px rgba(0,0,0,0.02);
            position: relative;
        }
        #reader button {
            background: var(--brand-blue) !important;
            color: white !important;
            border: none !important;
            padding: 0.8rem 1.5rem !important;
            border-radius: 0.5rem !important;
            font-family: 'Inter', sans-serif !important;
            font-weight: 600 !important;
            font-size: 0.95rem !important;
            cursor: pointer !important;
            transition: 0.2s !important;
            margin: 15px 5px !important;
            box-shadow: 0 4px 6px -1px rgba(14, 165, 233, 0.2) !important;
        }
        #reader button:hover { background: var(--brand-blue-hover) !important; transform: translateY(-1px); }
        #reader select {
            padding: 0.75rem !important;
            border-radius: 0.5rem !important;
            border: 1px solid var(--border-color) !important;
            font-family: 'Inter', sans-serif !important;
            margin-bottom: 15px !important;
            width: 90% !important;
            max-width: 400px !important;
            outline: none !important;
        }
        #reader__dashboard_section_csr span, #reader__dashboard_section_swaplink {
            font-family: 'Inter', sans-serif !important;
            color: var(--brand-blue) !important;
            text-decoration: none !important;
            font-weight: 600 !important;
        }
        #reader video {
            border-radius: 1rem !important;
            object-fit: cover;
        }

        .info-note {
            margin-top: 1.5rem;
            color: var(--brand-blue);
            font-size: 0.95rem;
            text-align: left;
            background: #f0f9ff;
            padding: 1rem 1.25rem;
            border-radius: 0.75rem;
            border: 1px solid #bae6fd;
            display: flex;
            align-items: flex-start;
            gap: 10px;
        }

        /* Scanning overlay effect */
        .scan-line {
            position: absolute;
            top: 0; left: 0; width: 100%; height: 4px;
            background: rgba(14, 165, 233, 0.8);
            box-shadow: 0 0 15px rgba(14, 165, 233, 0.8);
            animation: scan 2s linear infinite;
            display: none;
            z-index: 10;
        }
        @keyframes scan {
            0% { top: 0; }
            50% { top: 100%; }
            100% { top: 0; }
        }

        @media (max-width: 768px) { 
            .main-content { margin-left: 0; width: 100%; padding: 1.5rem; padding-top: 4rem; } 
            .scanner-card { padding: 1.5rem; }
        }
    </style>
</head>
<body>
<div class="dashboard-container">
    <?php include 'sidebar.php'; ?>
    <div class="main-content">
        <div class="header">
            <div class="page-title">
                <h1><i class="fas fa-qrcode" style="color: #0d9488; margin-right: 8px;"></i> QR Code Scanner</h1>
                <p>Scan an asset tag to view its profile and submit a request.</p>
            </div>
        </div>

        <div class="scanner-wrapper">
            <div class="scanner-card">
                <div class="scanner-header">
                    <h2><i class="fas fa-camera"></i> Scan to Proceed</h2>
                </div>
                
                <div style="position: relative;">
                    <div id="reader"></div>
                    <div class="scan-line" id="scanLine"></div>
                </div>
                
                <div class="info-note">
                    <i class="fas fa-info-circle" style="margin-top: 2px;"></i> 
                    <div>
                        <strong>Pro Tip:</strong> Position the QR code clearly within the camera frame. Upon successful scan, you will be instantly redirected to the asset's page.
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
    let html5QrcodeScanner;

    document.addEventListener("DOMContentLoaded", function() {
        html5QrcodeScanner = new Html5QrcodeScanner(
            "reader", 
            { 
                fps: 10, 
                qrbox: { width: 250, height: 250 }, 
                aspectRatio: 1.0,
                rememberLastUsedCamera: true,
                formatsToSupport: [
                    Html5QrcodeSupportedFormats.QR_CODE,
                    Html5QrcodeSupportedFormats.CODE_128,
                    Html5QrcodeSupportedFormats.CODE_39
                ],
                videoConstraints: { 
                    facingMode: "environment", 
                    focusMode: "continuous",
                    advanced: [{ zoom: 2.0 }]
                }
            },
            /* verbose= */ false
        );
        html5QrcodeScanner.render(onScanSuccess, onScanFailure);
    });

    function onScanSuccess(decodedText, decodedResult) {
        // 1. Pause scanner to prevent multiple triggers
        html5QrcodeScanner.pause();
        document.getElementById('scanLine').style.display = 'block';
        
        // 2. Play success beep safely
        try {
            const audio = new Audio('data:audio/mp3;base64,//NExAAAAANIAAAAAExBTUUzLjEwMKqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqq//NExAAAAANIAAAAAExBTUUzLjEwMKqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqq'); 
            audio.play().catch(e => console.log('Audio blocked by browser policy'));
        } catch(e) {}

        // 3. Show Redirecting Alert
        Swal.fire({
            title: 'QR Code Detected!',
            text: 'Redirecting to asset page...',
            icon: 'success',
            timer: 1500,
            showConfirmButton: false,
            didOpen: () => { Swal.showLoading() }
        });

        // 4. Smart Extraction: Check if decoded text is a URL containing 'tag='
        let searchTag = decodedText;
        if (decodedText.includes('tag=')) {
            try {
                let urlParts = decodedText.split('?');
                if (urlParts.length > 1) {
                    let urlParams = new URLSearchParams(urlParts[1]);
                    if (urlParams.has('tag')) {
                        searchTag = urlParams.get('tag');
                    }
                }
            } catch(e) {
                console.error("Error parsing URL params", e);
            }
        }

        // 5. Execute Redirect
        setTimeout(() => {
            window.location.href = 'borrow.php?tag=' + encodeURIComponent(searchTag);
        }, 1000);
    }

    function onScanFailure(error) {
        // Ignored to keep console clean while searching for a code
    }
</script>
</body>
</html>