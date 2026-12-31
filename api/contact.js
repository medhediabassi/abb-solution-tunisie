"use strict";
/**
 * Public project request endpoint. Supabase is the source of truth; email delivery is secondary.
 */
const crypto = require("crypto");
const { MAX_TOTAL, MIME, one, multi, esc, EMAIL_RE, send, originOk, parse, validateFiles, parseError } = require("./_shared.js");
const visitor = require("./_visitor.js");
const supabase = require("../lib/supabase.js");
const { consume } = require("../lib/rate-limit.js");

const EMAIL_TO = process.env.EMAIL_TO || "abbsolution.contact@gmail.com";
const UUID_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
const PHONE_RE = /^\+?[0-9().\-\s]{7,24}$/;
const PROJECT_TYPES = {
  electrical_studies: "Études et schémas électriques",
  switchboards: "Tableaux / TGBT / postes BT",
  mv_substations: "Cellules MT / postes de livraison et de transformation",
  photovoltaic: "Installation photovoltaïque (études et schémas)",
  manufacturing: "Dossier de fabrication",
  other: "Autre"
};

function readForm(fields) {
  const data = {
    name: one(fields.name, 120),
    company: one(fields.company, 120),
    email: one(fields.email, 160).toLowerCase(),
    phone: one(fields.phone, 40),
    project_type: PROJECT_TYPES[one(fields.type, 40)] || one(fields.type, 120),
    desired_delay: one(fields.delay, 80),
    description: multi(fields.message, 6000),
    language: ["fr", "en", "ar"].includes(one(fields.lang, 5)) ? one(fields.lang, 5) : "fr"
  };
  if (data.name.length < 2) return { error: { code: "name", message: "Nom invalide." } };
  if (!EMAIL_RE.test(data.email)) return { error: { code: "email", message: "Adresse e-mail invalide." } };
  if (data.phone && !PHONE_RE.test(data.phone)) return { error: { code: "phone", message: "Numéro de téléphone invalide." } };
  if (data.project_type.length < 2) return { error: { code: "type", message: "Type de projet obligatoire." } };
  if (data.description.length < 5) return { error: { code: "message", message: "Description du besoin manquante." } };
  return { data };
}

async function lookupDuplicate(submissionKey, email) {
  if (!submissionKey) return null;
  const q = new URLSearchParams({
    select: "id,reference,clients!inner(email)",
    submission_key: "eq." + submissionKey,
    "clients.email": "eq." + email,
    limit: "1"
  });
  const rows = await supabase.db("requests?" + q.toString());
  return rows[0] || null;
}

async function cleanupUploads(paths) {
  if (!paths.length) return;
  try { await supabase.deleteObjects(paths); }
  catch (e) { console.error("[contact] Private upload cleanup failed:", e && e.message); }
}

async function sendEmail(payload) {
  const response = await fetch("https://api.resend.com/emails", {
    method: "POST",
    headers: { Authorization: "Bearer " + process.env.RESEND_API_KEY, "Content-Type": "application/json" },
    body: JSON.stringify(payload),
    signal: AbortSignal.timeout(20000)
  });
  const raw = await response.text();
  let data = {};
  try { data = raw ? JSON.parse(raw) : {}; } catch (e) {}
  if (!response.ok) {
    const error = new Error("Resend rejected an email with HTTP " + response.status + ".");
    error.status = response.status;
    throw error;
  }
  return data.id || null;
}

async function recordNotification(requestId, recipient, type, status, providerId, error) {
  try {
    await supabase.rpc("log_notification", {
      p_request_id: requestId,
      p_recipient: recipient || "unconfigured",
      p_type: type,
      p_status: status,
      p_provider_id: providerId,
      p_error: error || null
    });
  } catch (e) {
    console.error("[contact] Could not record email notification:", e && e.message);
  }
}

async function notify(requestId, reference, data) {
  const configured = !!(process.env.RESEND_API_KEY && process.env.EMAIL_FROM);
  const from = process.env.EMAIL_FROM || "";
  const when = new Date().toLocaleString("fr-FR", { timeZone: "Africa/Tunis", dateStyle: "full", timeStyle: "medium" });
  const adminText = [
    "Nouvelle demande ABB SOLUTION",
    "Référence : " + reference,
    "Nom : " + data.name,
    "E-mail : " + data.email,
    "Téléphone : " + (data.phone || "—"),
    "Société : " + (data.company || "—"),
    "Type de projet : " + data.project_type,
    "Délai : " + (data.desired_delay || "Non précisé"),
    "Reçue le : " + when + " (heure de Tunis)",
    "",
    data.description,
    "",
    "Consultez les documents et gérez cette demande dans /admin."
  ].join("\n");
  const clientText = "Bonjour " + data.name + ",\n\nNous avons bien reçu votre demande " + reference + ". Notre équipe l’examinera et reviendra vers vous.\n\nABB SOLUTION";
  const messages = [
    { type: "admin_new_request", recipient: EMAIL_TO, subject: "Nouvelle demande " + reference + " – ABB SOLUTION", text: adminText },
    { type: "client_confirmation", recipient: data.email, subject: "Confirmation de réception " + reference + " – ABB SOLUTION", text: clientText }
  ];
  const result = {};
  for (const message of messages) {
    if (!configured || !message.recipient) {
      result[message.type] = false;
      await recordNotification(requestId, message.recipient, message.type, "skipped", null, configured ? "recipient_not_configured" : "email_not_configured");
      continue;
    }
    try {
      const id = await sendEmail({
        from,
        to: [message.recipient],
        reply_to: message.type === "admin_new_request" ? data.email : undefined,
        subject: message.subject,
        text: message.text,
        html: "<div style=\"font-family:Segoe UI,Arial,sans-serif;white-space:pre-wrap\">" + esc(message.text) + "</div>"
      });
      result[message.type] = true;
      await recordNotification(requestId, message.recipient, message.type, "sent", id, null);
    } catch (e) {
      result[message.type] = false;
      console.error("[contact] Email delivery failed (" + message.type + "):", e && e.message);
      await recordNotification(requestId, message.recipient, message.type, "failed", null, e && e.message);
    }
  }
  return result;
}

module.exports = async function handler(req, res) {
  res.setHeader("Cache-Control", "no-store");
  res.setHeader("X-Content-Type-Options", "nosniff");
  if (req.method !== "POST") {
    res.setHeader("Allow", "POST");
    return send(res, 405, { ok: false, code: "method", message: "Méthode non autorisée." });
  }
  if (!originOk(req)) return send(res, 403, { ok: false, code: "origin", message: "Origine non autorisée." });
  if (!/^multipart\/form-data/i.test(req.headers["content-type"] || "")) return send(res, 415, { ok: false, code: "type", message: "Format de requête invalide." });
  if (parseInt(req.headers["content-length"], 10) > MAX_TOTAL + 200000) return send(res, 413, { ok: false, code: "too_large", message: "Les documents dépassent la taille maximale autorisée." });

  try { supabase.config(); }
  catch (e) {
    console.error("[contact] Supabase configuration is missing:", e.message);
    return send(res, 503, { ok: false, code: "config", message: "Le service d’enregistrement n’est pas configuré." });
  }

  let withinLimit;
  try { withinLimit = await consume(req, "public-contact"); }
  catch (e) {
    console.error("[contact] Persistent rate limit failed:", e && e.message);
    return send(res, 503, { ok: false, code: "service", message: "Le service est temporairement indisponible. Réessayez plus tard." });
  }
  if (!withinLimit) return send(res, 429, { ok: false, code: "rate", message: "Trop de demandes. Réessayez dans quelques minutes." });

  const verified = visitor.read(req);
  if (visitor.required() && !verified) return send(res, 401, { ok: false, code: "signin", message: "Connexion requise pour envoyer la demande." });

  const parsed = await parse(req);
  const parseFailure = parseError(parsed);
  if (parseFailure) return send(res, parseFailure.status, { ok: false, code: parseFailure.code, message: parseFailure.message });
  const fields = parsed.fields;
  if (one(fields.website, 50)) return send(res, 400, { ok: false, code: "spam", message: "La demande n’a pas pu être vérifiée." });
  const elapsed = parseInt(fields.elapsed, 10);
  if (Number.isFinite(elapsed) && elapsed < 1500) return send(res, 400, { ok: false, code: "spam", message: "La demande n’a pas pu être vérifiée." });

  const valid = readForm(fields);
  if (valid.error) return send(res, 400, { ok: false, code: valid.error.code, message: valid.error.message });
  const checked = validateFiles(parsed.files);
  if (checked.error) return send(res, checked.error.status, { ok: false, code: checked.error.code, message: checked.error.message });

  const submissionKey = UUID_RE.test(String(fields.rid || "")) ? String(fields.rid).toLowerCase() : null;
  const data = valid.data;
  const verifiedData = verified ? { email: verified.email, provider: verified.provider } : null;
  if (submissionKey) {
    try {
      const duplicate = await lookupDuplicate(submissionKey, data.email);
      if (duplicate) return send(res, 200, { ok: true, saved: true, duplicate: true, reference: duplicate.reference, emailSent: false });
    } catch (e) {
      console.error("[contact] Could not check duplicate submission:", e && e.message);
      return send(res, 503, { ok: false, code: "service", message: "La demande n’a pas été enregistrée. Réessayez plus tard." });
    }
  }

  const requestId = crypto.randomUUID();
  const uploaded = [];
  const fileRows = [];
  try {
    for (const file of checked.atts) {
      const storagePath = "requests/" + requestId + "/" + crypto.randomUUID() + "_" + file.filename.replace(/[^\w.\-]+/g, "_");
      const contentType = MIME[file.ext] || "application/octet-stream";
      await supabase.upload(storagePath, file.buf, contentType);
      uploaded.push(storagePath);
      fileRows.push({ original_name: file.filename, storage_path: storagePath, content_type: contentType, size_bytes: file.size });
    }

    const created = await supabase.rpc("create_submission", {
      p_request_id: requestId,
      p_submission_key: submissionKey,
      p_client: { name: data.name, company: data.company, email: data.email, phone: data.phone },
      p_data: {
        project_type: data.project_type,
        desired_delay: data.desired_delay,
        description: data.description,
        language: data.language,
        verified_email: verifiedData && verifiedData.email,
        verified_provider: verifiedData && verifiedData.provider
      },
      p_files: fileRows
    });
    if (created.duplicate) {
      await cleanupUploads(uploaded);
      return send(res, 200, { ok: true, saved: true, duplicate: true, reference: created.reference, emailSent: false });
    }
    const email = await notify(created.id, created.reference, data);
    return send(res, 200, {
      ok: true,
      saved: true,
      reference: created.reference,
      emailSent: !!email.admin_new_request,
      confirmationSent: !!email.client_confirmation
    });
  } catch (e) {
    if (submissionKey) {
      try {
        const duplicate = await lookupDuplicate(submissionKey, data.email);
        if (duplicate) {
          await cleanupUploads(uploaded);
          return send(res, 200, { ok: true, saved: true, duplicate: true, reference: duplicate.reference, emailSent: false });
        }
      } catch (lookupError) {
        console.error("[contact] Could not verify an uncertain submission result:", lookupError && lookupError.message);
        return send(res, 503, { ok: false, code: "save", message: "La demande est en cours de vérification. Vérifiez votre boîte e-mail avant de la renvoyer." });
      }
    }
    await cleanupUploads(uploaded);
    console.error("[contact] Request persistence failed:", e && e.message);
    if (e.status === 413) return send(res, 413, { ok: false, code: "too_large", message: "Les documents dépassent la taille maximale autorisée." });
    return send(res, 503, { ok: false, code: "save", message: "La demande n’a pas pu être enregistrée. Vérifiez votre connexion et réessayez." });
  }
};
