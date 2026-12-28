const $ = (id) => document.getElementById(id);
const MB = 1024 * 1024;
const CELLS = 48;
const MAX = 200 * MB; // the browser hashes the file in memory

let upload = null;
let size = 0;
let sent = ""; // SHA-256 of the file in this browser
let requests = []; // { from, to, end }
let lost = null; // bytes that were written when the server died, but do not count
let watching = 0;

const mb = (bytes) => (bytes / MB).toFixed(1);
const amount = (bytes) => (bytes < MB / 10 ? `${(bytes / 1024).toFixed(1)} KB` : `${mb(bytes)} MB`);
const pause = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

async function get(path) {
  const response = await fetch(path, { cache: "no-store" });
  const body = await response.json();
  if (!response.ok) throw new Error(body.detail ?? body.title);
  return body;
}

function say(text, bad = false) {
  $("status").textContent = text;
  $("status").classList.toggle("bad", bad);
}

function buttons(state) {
  $("cut").disabled = $("kill").disabled = state !== "running";
  $("continue").disabled = state !== "broken";
  $("sample").disabled = $("file").disabled = state === "running" || state === "busy";
}

function cell(tag, text, className = "") {
  const node = document.createElement(tag);
  node.textContent = text;
  node.className = className;
  return node;
}

function draw() {
  const stored = requests.at(-1)?.to ?? 0;
  $("stored").textContent = mb(stored);
  $("total").textContent = size ? `of ${mb(size)} MB safely stored` : "MB safely stored";
  $("cells").replaceChildren(...Array.from({ length: CELLS }, (_, n) => {
    const middle = ((n + 0.5) / CELLS) * size;
    const owner = requests.findIndex(({ from, to }) => middle >= from && middle < to);
    const isLost = lost && middle >= lost.from && middle < lost.to;
    return cell("i", "", owner >= 0 ? (owner % 2 ? "even" : "odd") : isLost ? "lost" : "");
  }));
  $("keys").replaceChildren(...[
    requests.length > 0 && ["Stored by one request", "var(--teal)"],
    requests.length > 1 && ["by the next", "var(--light-teal)"],
    lost && ["Written, but not confirmed when the server died", "var(--coral)"],
  ].filter(Boolean).map(([text, color]) => {
    const key = cell("span", text);
    key.style.setProperty("--key", color);
    return key;
  }));
  if (requests.length) {
    $("requests").replaceChildren(...requests.map(({ from, to, end }, n) => {
      const row = document.createElement("tr");
      row.append(cell("td", String(n + 1)), cell("td", `${mb(from)} to ${mb(to)} MB`), cell("td", end ?? "Running"));
      return row;
    }));
  }
}

/** Shows what the server has recorded, not what the browser has sent. */
async function watch() {
  const me = ++watching;
  while (me === watching) {
    await refresh();
    await pause(150);
  }
}

async function refresh() {
  if (!upload?.url || !requests.length) return;
  try {
    const { offset } = await get(upload.url);
    requests.at(-1).to = Math.max(requests.at(-1).to, offset);
    if (lost && offset > lost.from) lost = null;
    draw();
  } catch {
    // The server may be dead at the moment. That is the point of this page.
  }
}

async function showFiles() {
  const { files } = await get("/api/files");
  $("files").replaceChildren(...files.slice(0, 6).map((file) => {
    const row = document.createElement("tr");
    row.append(cell("td", file.name || "(no name)"), cell("td", amount(file.size)), cell("td", `${file.sha256.slice(0, 16)}…`));
    return row;
  }));
  return files;
}

function go() {
  const from = requests.at(-1)?.to ?? 0;
  requests.push({ from, to: from, end: null });
  buttons("running");
  say("Uploading in one request.");
  draw();
  upload.start();
  watch();
}

async function begin(blob, name) {
  buttons("busy");
  [size, sent, requests, lost, upload] = [blob.size, "", [], null, null];
  $("what").textContent = name;
  $("sent").textContent = $("received").textContent = "-";
  $("verdict").textContent = "";
  draw();
  say("Hashing your file in the browser.");
  const hash = await crypto.subtle.digest("SHA-256", await blob.arrayBuffer());
  sent = Array.from(new Uint8Array(hash), (byte) => byte.toString(16).padStart(2, "0")).join("");
  $("sent").textContent = sent;

  upload = new tus.Upload(blob, {
    endpoint: "/api/uploads",
    retryDelays: null, // the client can do this alone, but here you are the one who continues
    storeFingerprintForResuming: false,
    metadata: { filename: name, sha256: sent },
    onError: (error) => broken("Server died", error),
    onSuccess: () => guarded(done)(),
  });
  go();
}

async function broken(how, error) {
  if (requests.at(-1).end) return;
  buttons("busy");
  watching++;
  requests.at(-1).end = how;
  const status = error?.originalResponse?.getStatus();
  if (status) {
    say(error.message, true);
    draw();
    return buttons("over");
  }
  say("The server is dead. Waiting for a new one.", true);
  while (!(await fetch("/health").then((response) => response.ok, () => false))) await pause(300);
  const killed = await get("/demo/killed").catch(() => null);
  await refresh();
  lost = killed && upload.url?.endsWith(killed.upload) ? killed : null;
  draw();
  say(`A new server is up. It has ${mb(requests.at(-1).to)} MB of your file.`);
  buttons("broken");
}

async function cut() {
  buttons("busy");
  watching++;
  await upload.abort();
  requests.at(-1).end = "Connection cut";
  await pause(700); // the server stores what it had already received
  await refresh();
  say(`The connection is gone. The server kept the ${mb(requests.at(-1).to)} MB that reached it.`);
  draw();
  buttons("broken");
}

async function done() {
  watching++;
  await refresh();
  requests.at(-1).end = "Complete";
  draw();
  const { sha256 } = await get(upload.url);
  $("received").textContent = sha256;
  const same = sha256 === sent;
  $("verdict").textContent = same ? "The same, byte for byte." : "Different!";
  $("verdict").classList.toggle("bad", !same);
  say(requests.length > 1 ? `Complete after ${requests.length} requests. No confirmed byte was sent twice.` : "Complete. Next time, break it on the way.");
  buttons("over");
  // The worker passes the event on within a moment.
  const id = upload.url.split("/").pop();
  for (let n = 0; n < 40 && !(await showFiles()).some((file) => file.upload_id === id); n++) await pause(250);
}

function guarded(action) {
  return async (...args) => {
    try {
      await action(...args);
    } catch (error) {
      say(error.message, true);
      buttons("over");
    }
  };
}

$("sample").addEventListener("click", guarded(() => {
  const parts = Array.from({ length: (24 * MB) / 65536 }, () => crypto.getRandomValues(new Uint8Array(65536)));
  return begin(new Blob(parts), "sample.bin");
}));
$("file").addEventListener("change", guarded(async ({ target }) => {
  const [file] = target.files;
  target.value = "";
  if (!file) return;
  if (file.size > MAX) throw new Error("This page hashes the file in memory. Choose one of up to 200 MB.");
  await begin(file, file.name);
}));
$("cut").addEventListener("click", guarded(cut));
$("kill").addEventListener("click", guarded(() => fetch("/demo/kill", { method: "POST" })));
$("continue").addEventListener("click", guarded(go));

draw();
guarded(showFiles)();
