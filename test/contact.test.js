"use strict";
const { test, before, after } = require("node:test");
const assert = require("node:assert/strict");
const http = require("node:http");
const crypto = require("node:crypto");

process.env.SUPABASE_URL = "https://unit-test.supabase.co";
process.env.SUPABASE_SERVICE_ROLE_KEY = "service_test_key";
process.env.SUPABASE_ANON_KEY = "anon_test_key";
process.env.RESEND_API_KEY = "re_test_key";
process.env.EMAIL_FROM = "ABB SOLUTION <contact@example.com>";
process.env.AUTH_SECRET = "test-secret-with-more-than-thirty-two-characters";

const handler = require("../api/contact.js");
const realFetch = global.fetch;
const db = { requests: [], uploads: [], emails: [], failCreate: false, failEmail: false, rate: new Map() };
global.fetch = async (url, opts) => {
  const u = String(url);
  if (u.startsWith("https://api.resend.com/")) {
    db.emails.push(JSON.parse(opts.body));
    if (db.failEmail) return new Response('{"message":"mail down"}', { status: 422 });
    return new Response('{"id":"mail_123"}', { status: 200 });
  }
  if (u.includes("/rest/v1/rpc/consume_submission_limit")) {
    const body = JSON.parse(opts.body), key = body.p_ip_hash;
    const count = (db.rate.get(key) || 0) + 1; db.rate.set(key, count);
    return new Response(JSON.stringify(count <= 5), { status: 200 });
  }
  if (u.includes("/rest/v1/requests?")) {
    const params = new URL(u).searchParams, key = params.get("submission_key");
    const row = db.requests.find((x) => x.submission_key === key && x.email === params.get("clients.email"));
    return new Response(JSON.stringify(row ? [{ id: row.id, reference: row.reference }] : []), { status: 200 });
  }
  if (u.includes("/storage/v1/object/request-files/")) {
    if (opts.method === "DELETE") return new Response("{}", { status: 200 });
    db.uploads.push({ url: u, body: Buffer.from(opts.body), contentType: opts.headers["Content-Type"] });
    return new Response('{"Key":"stored"}', { status: 200 });
  }
  if (u.includes("/rest/v1/rpc/create_submission")) {
    if (db.failCreate) return new Response('{"message":"database unavailable"}', { status: 500 });
    const body = JSON.parse(opts.body);
    const row = { id: body.p_request_id, reference: "ABB-2026-" + String(db.requests.length + 1).padStart(5, "0"), submission_key: body.p_submission_key, email: body.p_client.email, data: body };
    if (body.p_submission_key && db.requests.some((x) => x.submission_key === body.p_submission_key)) {
      const old = db.requests.find((x) => x.submission_key === body.p_submission_key);
      return new Response(JSON.stringify({ id: old.id, reference: old.reference, duplicate: true }), { status: 200 });
    }
    db.requests.push(row);
    return new Response(JSON.stringify({ id: row.id, reference: row.reference, duplicate: false }), { status: 200 });
  }
  if (u.includes("/rest/v1/rpc/log_notification")) return new Response("null", { status: 200 });
  return realFetch(url, opts);
};

let server, base, n = 0;
before(async () => {
  server = http.createServer((req, res) => {
    res.status = (code) => { res.statusCode = code; return res; };
    res.json = (value) => { res.setHeader("Content-Type", "application/json"); res.end(JSON.stringify(value)); };
    handler(req, res);
  });
  await new Promise((resolve) => server.listen(0, resolve));
  base = "http://127.0.0.1:" + server.address().port + "/api/contact";
});
after(() => server.close());

function form(extra = {}, files = []) {
  const fd = new FormData();
  const values = Object.assign({
    name: "Jean Dupont", company: "Client SA", email: "jean@client.com", phone: "+216 20 000 000",
    type: "Études et schémas électriques", delay: "Urgent", message: "Besoin d'une étude BT pour un atelier.",
    lang: "fr", elapsed: "5000", rid: crypto.randomUUID()
  }, extra);
  Object.entries(values).forEach(([key, value]) => fd.append(key, value));
  files.forEach((f) => fd.append("files", new Blob([f.data]), f.name));
  return fd;
}
const post = (fd, headers = {}) => realFetch(base, {
  method: "POST", body: fd,
  headers: Object.assign({ "x-forwarded-for": "10.0.0." + (++n) }, headers)
}).then(async (r) => ({ status: r.status, body: await r.json() }));
const pdf = Buffer.from("%PDF-1.4\n1 0 obj<<>>endobj\n%%EOF");

test("enregistre en base avant de confirmer et retourne la référence serveur", async () => {
  const rowCount = db.requests.length;
  const emailCount = db.emails.length;
  const result = await post(form());
  assert.equal(result.status, 200);
  assert.equal(result.body.ok, true);
  assert.equal(result.body.saved, true);
  assert.match(result.body.reference, /^ABB-2026-\d{5}$/);
  assert.equal(db.requests.length, rowCount + 1);
  assert.notEqual(db.requests.at(-1).id, db.requests.at(-1).submission_key);
  assert.equal(db.requests.at(-1).data.p_data.project_type, "Études et schémas électriques");
  assert.equal(result.body.emailSent, true);
  assert.equal(result.body.confirmationSent, true);
  assert.deepEqual(db.emails.slice(emailCount).map((email) => email.to), [
    ["abbsolution.contact@gmail.com"],
    ["jean@client.com"]
  ]);
});

test("les identifiants de catégorie envoyés par le formulaire multilingue sont normalisés", async () => {
  const result = await post(form({ type: "photovoltaic", lang: "en" }));
  assert.equal(result.status, 200);
  assert.equal(db.requests.at(-1).data.p_data.project_type, "Installation photovoltaïque (études et schémas)");
  assert.equal(db.requests.at(-1).data.p_data.language, "en");
});

test("documents sont validés puis téléversés dans le bucket privé avant la transaction", async () => {
  const before = db.uploads.length;
  const result = await post(form({}, [{ name: "plan.pdf", data: pdf }]));
  assert.equal(result.body.ok, true);
  const uploaded = db.uploads.slice(before);
  assert.equal(uploaded.length, 1);
  assert.match(uploaded[0].url, /request-files\/requests%2F|request-files\/requests\//);
  assert.equal(uploaded[0].contentType, "application/pdf");
  const entry = db.requests.at(-1).data.p_files[0];
  assert.equal(entry.original_name, "plan.pdf");
  assert.equal(entry.size_bytes, pdf.length);
});

test("une panne d’e-mail ne perd pas la demande enregistrée", async () => {
  db.failEmail = true;
  const result = await post(form());
  db.failEmail = false;
  assert.equal(result.status, 200);
  assert.equal(result.body.saved, true);
  assert.equal(result.body.emailSent, false);
  assert.equal(result.body.confirmationSent, false);
});

test("échec de Supabase ne renvoie jamais un succès", async () => {
  db.failCreate = true;
  const result = await post(form());
  db.failCreate = false;
  assert.equal(result.status, 503);
  assert.equal(result.body.ok, false);
  assert.equal(result.body.code, "save");
});

test("validation côté serveur : e-mail, téléphone, fichiers inconnus ou faux PDF", async () => {
  assert.equal((await post(form({ email: "pas-un-mail" }))).body.code, "email");
  assert.equal((await post(form({ phone: "call me" }))).body.code, "phone");
  assert.equal((await post(form({}, [{ name: "x.exe", data: Buffer.from("MZ") }]))).body.code, "file_type");
  assert.equal((await post(form({}, [{ name: "bad.pdf", data: Buffer.from("MZbad") }]))).body.code, "file_content");
});

test("honeypot, méthode, origine et limite persistante sont refusés explicitement", async () => {
  assert.equal((await post(form({ website: "spam" }))).body.code, "spam");
  assert.equal((await post(form(), { Origin: "https://other.invalid" })).status, 403);
  assert.equal((await realFetch(base)).status, 405);
  const ip = "203.0.113.99";
  let last;
  for (let i = 0; i < 6; i++) last = await post(form(), { "x-forwarded-for": ip });
  assert.equal(last.status, 429);
});

test("l’absence de Supabase échoue en mode fermé même si l’e-mail est configuré", async () => {
  const key = process.env.SUPABASE_SERVICE_ROLE_KEY;
  delete process.env.SUPABASE_SERVICE_ROLE_KEY;
  const result = await post(form());
  process.env.SUPABASE_SERVICE_ROLE_KEY = key;
  assert.equal(result.status, 503);
  assert.equal(result.body.ok, false);
  assert.equal(result.body.code, "config");
});
