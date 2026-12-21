/* Codes d'activation des écoles (administrateur) — v78
   - code d'activation secret par école : le directeur le saisit à la création de son compte → compte actif tout de suite ;
   - contact de vérification (téléphone / e-mail) : le directeur peut recevoir un code à 6 chiffres par SMS ou e-mail ;
   - sans code : le compte attend l'administrateur, puis est validé automatiquement après le délai de api/config.php.
   Le module utilise window.DGS_api / DGS_toast exposés par index.html et les styles de carte.css (fenêtre .ctOv). */
(function () {
  'use strict';
  var box = null, L = [], INFO = {}, avant = null;
  function $(s) { return box.querySelector(s); }
  function esc(t) { return String(t == null ? '' : t).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function api() { return window.DGS_api.apply(null, arguments); }
  function toast(type, texte) { if (window.DGS_toast) window.DGS_toast({ type: type, texte: texte }); }
  function fdate(ms) { if (!ms) return ''; var d = new Date(ms); return d.toLocaleDateString('fr-FR') + ', ' + d.toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' }); }

  function construire() {
    box = document.createElement('div');
    box.className = 'ctOv acOv'; box.id = 'activationEcoles'; box.hidden = true;
    box.setAttribute('role', 'dialog'); box.setAttribute('aria-modal', 'true'); box.setAttribute('aria-labelledby', 'acaTitre');
    box.innerHTML =
      '<div class="ctB"><div class="ctH"><div><h2 id="acaTitre">Codes d\'activation des écoles</h2><p>Activation des comptes directeurs · visible seulement par l\'administrateur</p></div>' +
      '<button type="button" class="b ico ctX" aria-label="Fermer" title="Fermer"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button></div>' +
      '<div class="ctC">' +
      '<div class="acaVoies">' +
      '<div class="acaV"><b>1. Code d\'activation</b><span>Remettez à chaque directeur le code de son école (lettre, téléphone, inspecteur). Avec ce code, son compte est actif dès sa création. Un code ne sert qu\'une fois.</span></div>' +
      '<div class="acaV"><b>2. Code par SMS ou e-mail</b><span id="acaCanaux"></span></div>' +
      '<div class="acaV"><b>3. Sans code</b><span id="acaAuto"></span></div></div>' +
      '<div class="acaBar"><input type="search" id="acaQ" placeholder="Rechercher une école, un code, une commune…" aria-label="Rechercher une école">' +
      '<select id="acaF" aria-label="Filtrer les écoles"><option value="">Toutes les écoles</option><option value="sans">Sans compte directeur</option><option value="libre">Code non utilisé</option><option value="contact">Sans contact de vérification</option></select>' +
      '<button type="button" class="b" id="acaGen">Générer les codes manquants</button>' +
      '<button type="button" class="b" id="acaImp">Imprimer les codes</button>' +
      '<button type="button" class="b" id="acaEss">Tester l\'envoi</button></div>' +
      '<form class="acaEssai" id="acaEssF" hidden><label for="acaEssC">Canal</label><select id="acaEssC"><option value="sms">SMS</option><option value="email">E-mail</option></select>' +
      '<label for="acaEssD">Envoyer à</label><input id="acaEssD" placeholder="Votre téléphone ou votre e-mail"><button type="submit" class="b go">Envoyer un message d\'essai</button></form>' +
      '<div class="acaTab"><table><thead><tr><th>École</th><th>Commune / Département</th><th>Compte directeur</th><th>Code d\'activation</th><th>Contact de vérification (SMS / e-mail)</th></tr></thead><tbody id="acaT"></tbody></table></div>' +
      '<p class="ctPied">Le contact de vérification est saisi ici par l\'administrateur, jamais par le directeur. Le directeur ne voit qu\'une partie du numéro ou de l\'adresse (ex. +509 •••• ••56).</p></div></div>';
    document.body.appendChild(box);
    $('.ctX').onclick = fermer;
    box.addEventListener('keydown', function (e) { if (e.key === 'Escape') { e.stopPropagation(); fermer(); } });
    box.addEventListener('click', function (e) { if (e.target === box) fermer(); });
    $('#acaQ').oninput = $('#acaF').onchange = rendu;
    $('#acaGen').onclick = function () { generer({ tous: 1 }, this); };
    $('#acaImp').onclick = imprimer;
    $('#acaEss').onclick = function () { var f = $('#acaEssF'); f.hidden = !f.hidden; if (!f.hidden) $('#acaEssD').focus(); };
    $('#acaEssF').onsubmit = function (e) {
      e.preventDefault(); var b = this.querySelector('button'); b.disabled = true;
      api('POST', 'activation_essai', { canal: $('#acaEssC').value, dest: $('#acaEssD').value.trim() })
        .then(function (j) { toast('ok', j.journal ? 'Mode essai : le message est écrit dans dgs/outils/envois_essai.log (aucun envoi réel).' : 'Message d\'essai envoyé. Vérifiez sa réception.'); })
        .catch(function (x) { toast('err', x && x.message || 'Envoi impossible'); })
        .then(function () { b.disabled = false; });
    };
  }

  function charger() {
    $('#acaT').innerHTML = '<tr><td colspan="5" class="acaVide">Chargement…</td></tr>';
    return api('GET', 'activation_liste').then(function (j) {
      L = j.ecoles || []; INFO = j;
      var c = [];
      c.push(j.sms ? 'SMS : ' + (j.sms === 'journal' ? 'mode essai (aucun envoi réel)' : 'actif') : 'SMS : non configuré');
      c.push(j.email ? 'E-mail : ' + (j.email === 'journal' ? 'mode essai (aucun envoi réel)' : 'actif') : 'E-mail : non configuré');
      $('#acaCanaux').textContent = 'Le directeur reçoit un code à 6 chiffres sur le téléphone ou l\'e-mail enregistré ici pour son école. ' + c.join(' · ') + ' (réglage : api/config.php).';
      $('#acaAuto').textContent = j.auto_heures > 0
        ? 'Le compte attend votre validation dans Gestion des comptes. Sans refus de votre part, il est validé automatiquement après ' + j.auto_heures + ' h.'
        : 'Le compte attend votre validation dans Gestion des comptes (validation automatique désactivée).';
      rendu();
    }).catch(function (x) { $('#acaT').innerHTML = '<tr><td colspan="5" class="acaVide">Impossible de charger la liste : ' + esc(x && x.message || 'erreur') + '</td></tr>'; });
  }

  function filtre() {
    var q = $('#acaQ').value.trim().toLowerCase(), f = $('#acaF').value;
    return L.filter(function (e) {
      if (q && (e.nom + ' ' + e.code + ' ' + e.commune + ' ' + e.departement).toLowerCase().indexOf(q) < 0) return false;
      if (f === 'sans') return !e.directeur;
      if (f === 'libre') return e.secret && !e.secret_utilise;
      if (f === 'contact') return !e.tel && !e.email;
      return true;
    });
  }

  function rendu() {
    var tb = $('#acaT'), R = filtre(); tb.innerHTML = '';
    if (!R.length) { tb.innerHTML = '<tr><td colspan="5" class="acaVide">Aucune école.</td></tr>'; return; }
    R.forEach(function (e) {
      var tr = document.createElement('tr');
      var dir = e.directeur
        ? '<span class="etat ' + (e.directeur.en_attente ? 'att' : 'on') + '">' + (e.directeur.en_attente ? 'À valider' : 'Actif') + '</span><small data-notr>' + esc(e.directeur.nom) + '</small>'
        : '<span class="etat off">Aucun compte</span>';
      var code;
      if (e.secret && e.secret_utilise) code = '<span class="acaCode use" data-notr>' + esc(e.secret) + '</span><small>Utilisé le ' + esc(fdate(e.secret_utilise)) + '</small>';
      else if (e.secret) code = '<span class="acaCode" data-notr>' + esc(e.secret) + '</span><small>Créé le ' + esc(fdate(e.secret_cree)) + '</small>';
      else code = '<span class="acaSans">Pas de code</span>';
      tr.innerHTML = '<td><b data-notr>' + esc(e.nom || '(sans nom)') + '</b><small data-notr>' + esc(e.code) + '</small></td>' +
        '<td data-notr>' + esc(e.commune || '') + (e.departement ? '<small>' + esc(e.departement) + '</small>' : '') + '</td>' +
        '<td>' + dir + '</td><td class="acaC">' + code + '</td>' +
        '<td class="acaK"><div class="acaKi"><input type="tel" class="aT" placeholder="Téléphone (8 chiffres)" aria-label="Téléphone de vérification">' +
        '<input type="email" class="aE" placeholder="E-mail" aria-label="E-mail de vérification"><button type="button" class="b aS">Enregistrer</button></div>' +
        (e.tel_fiche && !e.tel ? '<small>Fiche : <span data-notr>' + esc(e.tel_fiche) + '</span> <button type="button" class="lnk aR">reprendre</button></small>' : '') + '</td>';
      tr.querySelector('.aT').value = e.tel || ''; tr.querySelector('.aE').value = e.email || '';
      var bg = document.createElement('button'); bg.type = 'button'; bg.className = 'b';
      bg.textContent = e.secret ? 'Nouveau code' : 'Générer';
      bg.title = e.secret ? 'Remplacer ce code : l\'ancien ne fonctionnera plus' : 'Créer un code d\'activation pour cette école';
      bg.onclick = function () {
        if (!e.secret) return generer({ codes: [e.code], regenerer: 1 }, bg);
        var q = { titre: 'Remplacer ce code ?', texte: 'Le code ' + e.secret + ' de ' + (e.nom || e.code) + ' ne fonctionnera plus. Remettez le nouveau code au directeur.', ok: 'Créer un nouveau code', danger: true };
        Promise.resolve(window.DGS_confirmer ? window.DGS_confirmer(q) : window.confirm(q.texte)).then(function (oui) { if (oui) generer({ codes: [e.code], regenerer: 1 }, bg); });
      };
      tr.querySelector('.acaC').appendChild(bg);
      var r = tr.querySelector('.aR'); if (r) r.onclick = function () { tr.querySelector('.aT').value = e.tel_fiche; tr.querySelector('.aT').focus(); };
      tr.querySelector('.aS').onclick = function () {
        var b = this; b.disabled = true;
        api('POST', 'activation_contact', { code: e.code, tel: tr.querySelector('.aT').value.trim(), email: tr.querySelector('.aE').value.trim() })
          .then(function (j) { e.tel = j.tel; e.email = j.email; tr.querySelector('.aT').value = j.tel; toast('ok', 'Contact de vérification enregistré pour ' + (e.nom || e.code) + '.'); })
          .catch(function (x) { toast('err', x && x.message || 'Enregistrement impossible'); })
          .then(function () { b.disabled = false; });
      };
      tb.appendChild(tr);
    });
  }

  function generer(corps, b) {
    b.disabled = true;
    api('POST', 'activation_generer', corps).then(function (j) {
      toast('ok', j.generes ? j.generes + ' code(s) d\'activation créé(s).' : 'Aucun code à créer : chaque école sans compte directeur a déjà son code.');
      return charger();
    }).catch(function (x) { toast('err', x && x.message || 'Action impossible'); }).then(function () { b.disabled = false; });
  }

  /* une carte par école (code non utilisé, pas encore de compte directeur) à découper et remettre au directeur */
  function imprimer() {
    var R = filtre().filter(function (e) { return e.secret && !e.secret_utilise && !e.directeur; });
    if (!R.length) return toast('info', 'Aucun code à imprimer : générez d\'abord les codes, ou changez le filtre.');
    var w = window.open('', '_blank');
    if (!w) return toast('err', 'Autorisez les fenêtres pop-up pour imprimer.');
    var h = '<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8"><title>Codes d\'activation - Plateforme DGS / DEF</title><style>' +
      'body{font:14px/1.45 Arial,sans-serif;color:#0B2A5B;margin:18px}h1{font-size:18px;margin:0 0 4px}p.s{margin:0 0 14px;color:#555}' +
      '.c{border:1.5px dashed #0B2A5B;border-radius:8px;padding:12px 14px;margin:0 0 12px;page-break-inside:avoid}' +
      '.c h2{font-size:15px;margin:0 0 2px}.c .m{color:#555;font-size:12px}.k{font:700 24px/1.2 "Courier New",monospace;letter-spacing:3px;color:#C8102E;margin:8px 0}' +
      '.c ol{margin:6px 0 0 18px;padding:0;font-size:12.5px}.kr{margin-top:6px;font-size:12px;color:#333}</style></head><body>' +
      '<h1>Codes d\'activation des comptes directeurs</h1><p class="s">MENFP · Plateforme DGS / DEF · imprimé le ' + esc(new Date().toLocaleDateString('fr-FR')) + ' · à remettre uniquement au directeur ou à la directrice de chaque école</p>';
    R.forEach(function (e) {
      h += '<div class="c"><h2>' + esc(e.nom || e.code) + '</h2><div class="m">Code de l\'école : ' + esc(e.code) + ' · ' + esc(e.commune || '') + (e.departement ? ', ' + esc(e.departement) : '') + '</div>' +
        '<div class="k">' + esc(e.secret) + '</div>' +
        '<ol><li>Page de connexion de la plateforme → « Créer un compte ».</li><li>Tapez le code de l\'école (' + esc(e.code) + '), puis vérifiez votre établissement.</li>' +
        '<li>Écrivez votre nom, votre mot de passe, et ce code dans « Code d\'activation » : votre compte est actif tout de suite.</li></ol>' +
        '<div class="kr">Kreyòl : sou paj koneksyon an, klike « Kreye yon kont », tape kòd lekòl la, epi mete kòd sa a nan « Kòd aktivasyon ». Kont ou ap aktif touswit. Kòd la sèvi yon sèl fwa : pa bay pèsonn li.</div></div>';
    });
    w.document.write(h + '<script>window.onload=function(){window.print()}<\/script></body></html>'); w.document.close();
  }

  function ouvrir() {
    if (!box) construire();
    avant = document.activeElement; box.hidden = false; document.body.classList.add('ctOuvert');
    setTimeout(function () { $('.ctX').focus(); }, 0);
    charger();
  }
  function fermer() {
    if (!box || box.hidden) return;
    box.hidden = true; document.body.classList.remove('ctOuvert');
    if (avant && avant.focus) try { avant.focus(); } catch (x) { }
  }
  window.DGS_ACTIVATION = { ouvrir: ouvrir, fermer: fermer };
})();
