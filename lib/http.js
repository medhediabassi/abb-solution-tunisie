"use strict";

const { send } = require("../api/_shared.js");

function readJson(req, limit) {
  if (req.body && typeof req.body === "object" && !Buffer.isBuffer(req.body)) {
    if (JSON.stringify(req.body).length > (limit || 20000)) return Promise.reject(Object.assign(new Error("Request body too large."), { status: 413 }));
    return Promise.resolve(req.body);
  }
  return new Promise((resolve, reject) => {
    let text = "", over = false;
    req.on("data", (chunk) => {
      if (over) return;
      if (text.length + chunk.length > (limit || 20000)) {
        over = true;
        text = "";
      } else text += chunk;
    });
    req.on("end", () => {
      if (over) return reject(Object.assign(new Error("Request body too large."), { status: 413 }));
      try { resolve(JSON.parse(text || "{}")); }
      catch (e) { reject(Object.assign(new Error("Invalid JSON body."), { status: 400 })); }
    });
    req.on("error", reject);
  });
}

function jsonError(res, error) {
  if (error.status === 401) return send(res, 401, { ok: false, code: "auth", message: "Authentification requise ou expirée." });
  if (error.status === 403) return send(res, 403, { ok: false, code: "forbidden", message: "Action réservée aux administrateurs." });
  if (error.status === 404) return send(res, 404, { ok: false, code: "not_found", message: "Ressource introuvable." });
  if (error.status === 409) return send(res, 409, { ok: false, code: "conflict", message: "La demande a été modifiée ailleurs." });
  if (error.status === 413) return send(res, 413, { ok: false, code: "too_large", message: "Requête trop volumineuse." });
  if (error.status === 429) return send(res, 429, { ok: false, code: "rate", message: "Trop de tentatives. Réessayez plus tard." });
  if (error.status === 400) return send(res, 400, { ok: false, code: "invalid", message: error.message });
  console.error("[admin-api] request failed:", error && error.message, error && error.status ? "HTTP " + error.status : "");
  return send(res, 503, { ok: false, code: "service", message: "Service temporairement indisponible. Consultez les journaux du serveur." });
}

function requireMethod(req, methods) {
  if (!methods.includes(req.method)) {
    const error = new Error("Méthode non autorisée.");
    error.status = 405;
    error.allow = methods.join(", ");
    throw error;
  }
}

function sendError(res, error) {
  if (error.status === 405) {
    res.setHeader("Allow", error.allow);
    return send(res, 405, { ok: false, code: "method", message: error.message });
  }
  return jsonError(res, error);
}

module.exports = { readJson, jsonError, sendError, requireMethod };
