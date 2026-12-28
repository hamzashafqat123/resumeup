// Uploads stdin with tus-js-client. Usage: node upload.mjs <port> <break|chunks|stop|delete>
import net from "node:net";
import { buffer } from "node:stream/consumers";
import * as tus from "tus-js-client";

const [port, scenario] = [Number(process.argv[2]), process.argv[3]];
const data = await buffer(process.stdin);

/** A bad network: a proxy that cuts both sides after a number of bytes from the client. */
function badNetwork(cuts) {
  const state = { breaks: 0 };
  const proxy = net.createServer((client) => {
    const server = net.connect(port, "127.0.0.1");
    let left = cuts[state.breaks] ?? Infinity;
    const cut = () => { client.destroy(); server.destroy(); };
    client.on("data", (bytes) => {
      if (bytes.length < left) {
        left -= bytes.length;
        if (!server.write(bytes)) { client.pause(); server.once("drain", () => client.resume()); }
        return;
      }
      state.breaks++;
      const last = bytes.subarray(0, left);
      left = Infinity;
      client.pause();
      server.write(last, cut);
    });
    server.pipe(client);
    client.on("error", cut).on("close", () => server.destroy());
    server.on("error", cut).on("close", () => client.destroy());
  });
  return new Promise((resolve) => proxy.listen(0, "127.0.0.1", () => resolve({ state, proxy, port: proxy.address().port })));
}

function upload(options) {
  return new Promise((resolve, reject) => {
    const upload = new tus.Upload(data, {
      endpoint: `http://127.0.0.1:${port}/api/uploads`,
      retryDelays: Array(40).fill(20),
      onError: reject,
      onSuccess: () => resolve(upload),
      ...options,
    });
    upload.start();
  });
}

const idOf = (url) => url.split("/").pop();
const answer = (result) => { console.log(JSON.stringify(result)); process.exit(0); };

if (scenario === "break") {
  // The first cut hits while the upload is being created, the others in the middle of the data.
  const { state, port: proxy } = await badNetwork([50, 1000, 300_000, 1_500, 700_000, 200_000, 900, 400_000]);
  const done = await upload({ endpoint: `http://127.0.0.1:${proxy}/api/uploads` });
  answer({ id: idOf(done.url), length: data.length, breaks: state.breaks });
}
if (scenario === "chunks") {
  const done = await upload({ chunkSize: 130_000, metadata: { filename: "Übergröße.bin", empty: "" } });
  answer({ id: idOf(done.url) });
}

// stop, delete: let go as soon as something has been stored.
const first = new tus.Upload(data, { endpoint: `http://127.0.0.1:${port}/api/uploads`, chunkSize: 200_000, retryDelays: null });
await new Promise((resolve, reject) => {
  first.options.onError = reject;
  first.options.onChunkComplete = resolve;
  first.start();
});
await first.abort(scenario === "delete");
if (scenario === "delete") {
  answer({ id: idOf(first.url) });
}
let continuedAt = null;
const done = await upload({ uploadUrl: first.url, endpoint: undefined, onProgress: (sent) => { continuedAt ??= sent; } });
answer({ id: idOf(done.url), continuedAt });
