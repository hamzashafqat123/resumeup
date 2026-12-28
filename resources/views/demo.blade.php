<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>ResumeUp - break an upload, and continue it</title>
  <link rel="icon" href="data:,">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Instrument+Serif&family=Inter+Tight:wght@400;500;600&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="/demo.css">
</head>
<body>
  <header class="top">
    <div>
      <h1>ResumeUp</h1>
      <p class="tagline">Break an upload at any byte, on either side. It continues where it stopped, and the file that arrives is the file you sent.</p>
    </div>
    <nav><a href="/docs/api">API docs</a></nav>
  </header>

  <main>
    <section class="panel" aria-label="Upload">
      <div class="actions">
        <button type="button" id="sample">Upload a 24 MB sample</button>
        <label class="button quiet"><input type="file" id="file">Choose a file</label>
      </div>
      <p class="label" id="what">Start an upload. The disk is slowed down here, so that you have time to break it.</p>
      <p class="amount"><span id="stored">0.0</span> <small id="total">MB safely stored</small></p>
      <div class="cells" id="cells" role="img" aria-label="The file, one cell for each part"></div>
      <p class="keys" id="keys"></p>
      <p class="status" id="status" role="status"></p>
      <div class="actions">
        <button type="button" class="break" id="cut" disabled>Cut the connection</button>
        <button type="button" class="break" id="kill" disabled>Kill the server</button>
        <button type="button" id="continue" disabled>Continue</button>
      </div>
    </section>

    <section aria-label="What happened">
      <h2>Requests</h2>
      <table class="requests">
        <thead><tr><th>PATCH</th><th>Bytes stored</th><th>How it ended</th></tr></thead>
        <tbody id="requests"><tr><td colspan="3" class="empty">Nothing yet</td></tr></tbody>
      </table>
      <h2>SHA-256</h2>
      <dl>
        <dt>Your file, hashed in this browser</dt><dd id="sent">-</dd>
        <dt>The stored file, hashed on the server's disk</dt><dd id="received">-</dd>
      </dl>
      <p class="verdict" id="verdict"></p>
    </section>
  </main>

  <section aria-label="Files">
    <h2>Files that the application was told about</h2>
    <table class="files">
      <thead><tr><th>Name</th><th>Size</th><th>SHA-256</th></tr></thead>
      <tbody id="files"></tbody>
    </table>
  </section>

  <footer>
    <span>The server is a real process, and it is really killed. The client on this page is tus-js-client.</span>
    <span>Hamza Shafqat &middot; <a href="https://hamza-shafqat.pages.dev">hamza-shafqat.pages.dev</a></span>
  </footer>

  <script src="/tus.min.js"></script>
  <script src="/demo.js"></script>
</body>
</html>
