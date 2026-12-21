/* Guide « Créer un compte » (page de connexion), en français et en créole haïtien.
   Ouvert par « Comment créer un compte » et par « Guide » dans la création de compte.
   Le guide n'est pas traduit automatiquement (data-notr) : chaque langue a son propre texte.
   « Imprimer le guide » imprime les deux langues. */
(function () {
  'use strict';
  var IMG = 'img/guide/';
  var T = {
    fr: {
      onglet: 'Français', titre: 'Guide : créer un compte', sous: 'Plateforme DGS / DEF · MENFP',
      qui: 'Qui peut créer un compte ?',
      quiDir: '<b>Directeur ou directrice d\'école</b> : vous créez votre compte vous-même, avec le code de votre école. Suivez les étapes ci-dessous.',
      quiAutres: '<b>Évaluateur, agent DGS, pédagogue (DEF)</b> : ne créez pas de compte. L\'administrateur de la plateforme crée votre compte et vous remet votre nom d\'utilisateur et votre mot de passe.',
      avant: 'Avant de commencer',
      avantL: [
        '<b>Le code de confirmation de votre école.</b> C\'est le code de l\'école enregistré dans la plateforme (sur la fiche DGS ou DEF de l\'école). Si vous ne le connaissez pas, demandez-le à l\'administrateur.',
        '<b>Un mot de passe fort</b> : au moins 8 caractères, avec une majuscule, une minuscule, un chiffre et un caractère spécial (! @ # $ % * ?). Une jauge sous le champ indique s\'il est assez fort. Choisissez-en un que vous seul connaissez.',
        '<b>Le code d\'activation</b> (facultatif) : un code comme <i>K7M4-2QXP</i> remis par l\'administrateur, ou un code à 6 chiffres reçu par SMS ou e-mail. Avec ce code, votre compte est activé tout de suite.',
        '<b>Chrome, Edge ou Firefox</b>, sur un ordinateur ou un téléphone, et l\'accord pour <b>partager votre position</b> : la plateforme la demande à chaque connexion.'],
      etapes: 'Les étapes',
      E: [
        ['Ouvrir la création de compte', 'Sur la page de connexion, cliquez sur <b>« Créer un compte »</b>, en bas du formulaire.', 'etape0.jpg', 'Bouton « Créer un compte » sur la page de connexion'],
        ['Saisir le code de l\'école', 'Tapez le <b>code de confirmation</b> de votre école, exactement comme il est écrit (lettres, chiffres et tirets), puis cliquez sur <b>« Continuer »</b>.', 'etape1.jpg', 'Étape 1 : champ « Code de confirmation » et bouton « Continuer »'],
        ['Vérifier votre école', 'La plateforme affiche l\'école qui correspond au code : nom, code, commune, département. Si c\'est bien votre école, cliquez sur <b>« Oui, c\'est mon établissement »</b>. Sinon, cliquez sur <b>« Ce n\'est pas mon établissement »</b> et vérifiez le code.', 'etape2.jpg', 'Étape 2 : fiche de l\'école à vérifier'],
        ['Nom, mot de passe et code d\'activation', 'Écrivez votre <b>nom et prénom</b>, puis votre <b>mot de passe</b> deux fois (l\'œil à droite permet de le voir). Si vous avez un <b>code d\'activation</b>, tapez-le dans la case prévue. Vous pouvez aussi cliquer sur <b>« Par SMS »</b> ou <b>« Par e-mail »</b> pour recevoir un code à 6 chiffres (ces boutons apparaissent seulement si l\'administrateur a enregistré un contact pour votre école). Sans code, laissez la case vide. Cliquez sur <b>« Créer mon compte »</b>.', 'etape3.jpg', 'Étape 3 : nom, mot de passe et code d\'activation'],
        ['Compte activé ou en attente', '<b>Avec un code correct</b> : le message vert « Votre compte est activé » s\'affiche, vous pouvez vous connecter tout de suite. <b>Sans code</b> : le message orange indique que <b>l\'administrateur doit valider</b> votre compte. S\'il ne le refuse pas, il est validé automatiquement à la date indiquée (en général 48 h). Notez ce qui est écrit sur la ligne <b>« Connexion avec »</b>, puis cliquez sur <b>« Retour à la connexion »</b>.', 'etape4.jpg', 'Étape 4 : compte créé, en attente de validation'],
        ['Première connexion', 'Une fois le compte activé ou validé, connectez-vous avec le code de l\'école et votre mot de passe. Le navigateur affiche en haut de l\'écran : <i>« … veut connaître votre position »</i>. Cliquez sur <b>« Autoriser »</b>. Sans cela, la plateforme reste fermée (écran « Compte suspendu »).', '', '']],
      suite: 'Les fois suivantes : se connecter',
      suiteL: [
        'Ouvrez la page de connexion de la plateforme.',
        'Dans <b>« Nom d\'utilisateur ou code de l\'école »</b>, tapez le <b>code de votre école</b> (ou votre nom d\'utilisateur).',
        'Tapez votre <b>mot de passe</b>, puis cliquez sur <b>« Se connecter »</b>.',
        'Si le navigateur le demande, cliquez sur <b>« Autoriser »</b> pour la position.'],
      pb: 'En cas de problème', pbT: ['Message ou situation', 'Que faire'],
      P: [
        ['« Ce code ne correspond à aucun établissement enregistré »', 'Vérifiez le code (tirets, lettres, chiffres). S\'il est juste, l\'école n\'est peut-être pas encore dans la plateforme : contactez l\'administrateur.'],
        ['« Un compte directeur existe déjà pour cet établissement »', 'Il n\'y a qu\'un compte directeur par école. Connectez-vous avec le code de l\'école et votre mot de passe. Si ce compte n\'est pas le vôtre, contactez l\'administrateur.'],
        ['« Mot de passe : au moins 8 caractères… » ou « Les deux mots de passe ne sont pas identiques »', 'Choisissez au moins 8 caractères avec une majuscule, une minuscule, un chiffre et un caractère spécial, et tapez exactement le même mot de passe deux fois.'],
        ['« … il attend la validation de l\'administrateur »', 'Votre compte n\'est pas encore validé. Patientez jusqu\'à la date indiquée (validation automatique), ou contactez l\'administrateur pour qu\'il le valide tout de suite.'],
        ['« Code d\'activation incorrect ou expiré »', 'Vérifiez le code (un code d\'activation ne sert qu\'une fois ; un code reçu par SMS ou e-mail est valable 15 minutes). Vous pouvez aussi laisser la case vide : l\'administrateur validera votre compte.'],
        ['« Trop de codes incorrects »', 'Attendez 10 minutes avant de réessayer, ou contactez l\'administrateur.'],
        ['« Compte suspendu » après la connexion', 'Cliquez sur le cadenas à gauche de l\'adresse du site, mettez <b>Position</b> sur <b>Autoriser</b>, puis cliquez sur <b>« Réessayer »</b>.'],
        ['Mot de passe oublié', 'Contactez l\'administrateur : il vous donnera un nouveau mot de passe.']],
      fin: 'Gardez votre mot de passe pour vous : ne le donnez à personne, même à un collègue.',
      go: 'Créer mon compte maintenant', imp: 'Imprimer le guide', fermer: 'Fermer le guide', etape: 'Étape'
    },
    kr: {
      onglet: 'Kreyòl ayisyen', titre: 'Gid : kreye yon kont', sous: 'Platfòm DGS / DEF · MENFP',
      qui: 'Kiyès ki ka kreye yon kont ?',
      quiDir: '<b>Direktè oswa direktris lekòl</b> : se ou menm ki kreye kont ou, ak kòd lekòl ou a. Swiv etap ki anba yo.',
      quiAutres: '<b>Evalyatè, ajan DGS, pedagòg (DEF)</b> : pa kreye kont. Se administratè platfòm nan ki kreye kont ou, epi li ba ou non itilizatè ou ak modpas ou.',
      avant: 'Anvan ou kòmanse',
      avantL: [
        '<b>Kòd konfimasyon lekòl ou a.</b> Se kòd lekòl la ki anrejistre nan platfòm nan (sou fich DGS oswa DEF lekòl la). Si ou pa konnen l, mande administratè a li.',
        '<b>Yon modpas</b> ki gen omwen 8 karaktè, ak lèt ak chif (egzanp fòm : <i>Ecole2026</i>). Chwazi yon modpas se ou sèl ki konnen l.',
        '<b>Kòd aktivasyon an</b> (si ou genyen l) : yon kòd tankou <i>K7M4-2QXP</i> administratè a ba ou, oswa yon kòd 6 chif ou resevwa pa SMS oswa imèl. Avèk kòd sa a, kont ou aktive touswit.',
        '<b>Chrome, Edge oswa Firefox</b>, sou yon òdinatè oswa yon telefòn, epi dakò pou <b>pataje pozisyon ou</b> : platfòm nan mande l chak fwa ou konekte.'],
      etapes: 'Etap yo',
      E: [
        ['Louvri kreyasyon kont lan', 'Sou paj koneksyon an, klike sou <b>« Kreye yon kont / Créer un compte »</b>, anba fòmilè a.', 'etape0.jpg', 'Bouton « Créer un compte » sou paj koneksyon an'],
        ['Tape kòd lekòl la', 'Tape <b>kòd konfimasyon</b> lekòl ou a, egzakteman jan l ekri a (lèt, chif ak tirè), epi klike sou <b>« Kontinye / Continuer »</b>.', 'etape1.jpg', 'Etap 1 : chan « Code de confirmation » ak bouton « Kontinye / Continuer »'],
        ['Verifye lekòl ou a', 'Platfòm nan montre lekòl ki koresponn ak kòd la : non, kòd, komin, depatman. Si se lekòl ou a vre, klike sou <b>« Wi, se etablisman mwen / Oui, c\'est mon établissement »</b>. Si se pa li, klike sou <b>« Se pa etablisman mwen / Ce n\'est pas mon établissement »</b> epi verifye kòd la.', 'etape2.jpg', 'Etap 2 : enfòmasyon lekòl la pou verifye'],
        ['Non, modpas ak kòd aktivasyon', 'Ekri <b>non ak prenon</b> ou, epi <b>modpas</b> ou de fwa (ti je ki adwat la pèmèt ou wè l). Si ou gen yon <b>kòd aktivasyon</b>, tape l nan kaz ki pou sa a. Ou ka klike tou sou <b>« Pa SMS / Par SMS »</b> oswa <b>« Pa imèl / Par e-mail »</b> pou w resevwa yon kòd 6 chif (bouton sa yo parèt sèlman si administratè a anrejistre yon kontak pou lekòl ou). Si ou pa gen kòd, kite kaz la vid. Klike sou <b>« Kreye kont mwen / Créer mon compte »</b>.', 'etape3.jpg', 'Etap 3 : non, modpas ak kòd aktivasyon'],
        ['Kont aktive oswa k ap tann', '<b>Avèk yon kòd ki bon</b> : mesaj vèt « Kont ou aktive » parèt, ou ka konekte touswit. <b>San kòd</b> : mesaj oranj lan di <b>administratè a dwe valide</b> kont ou. Si li pa refize l, kont lan valide otomatikman nan dat ki ekri a (anjeneral 48 è). Note sa ki ekri sou liy <b>« Konekte ak / Connexion avec »</b> nan, epi klike sou <b>« Retounen nan koneksyon an / Retour à la connexion »</b>.', 'etape4.jpg', 'Etap 4 : kont lan kreye, l ap tann validasyon'],
        ['Premye koneksyon', 'Lè kont lan aktive oswa valide, konekte ak kòd lekòl la ak modpas ou. Navigatè a montre anlè ekran an : <i>« … veut connaître votre position »</i>. Klike sou <b>« Autoriser »</b>. Si ou pa fè sa, platfòm nan rete fèmen (ekran « Kont sispann / Compte suspendu »).', '', '']],
      suite: 'Lòt fwa yo : konekte',
      suiteL: [
        'Louvri paj koneksyon platfòm nan.',
        'Nan <b>« Non itilizatè oswa kòd lekòl la / Nom d\'utilisateur ou code de l\'école »</b>, tape <b>kòd lekòl ou a</b> (oswa non itilizatè ou).',
        'Tape <b>modpas</b> ou, epi klike sou <b>« Konekte / Se connecter »</b>.',
        'Si navigatè a mande l, klike sou <b>« Autoriser »</b> pou pozisyon an.'],
      pb: 'Si gen pwoblèm', pbT: ['Mesaj oswa sitiyasyon', 'Sa pou w fè'],
      P: [
        ['« Ce code ne correspond à aucun établissement enregistré »', 'Verifye kòd la (tirè, lèt, chif). Si l kòrèk, petèt lekòl la poko nan platfòm nan : kontakte administratè a.'],
        ['« Un compte directeur existe déjà pour cet établissement »', 'Gen yon sèl kont direktè pou chak lekòl. Konekte ak kòd lekòl la ak modpas ou. Si kont sa a pa pou ou, kontakte administratè a.'],
        ['« Mot de passe : au moins 8 caractères… » oswa « Les deux mots de passe ne sont pas identiques »', 'Chwazi omwen 8 karaktè ak yon lèt majiskil, yon lèt miniskil, yon chif ak yon karaktè espesyal, epi tape egzakteman menm modpas la de fwa.'],
        ['« … il attend la validation de l\'administrateur »', 'Kont ou poko valide. Tann jiska dat ki ekri a (validasyon otomatik), oswa kontakte administratè a pou l valide l touswit.'],
        ['« Code d\'activation incorrect ou expiré »', 'Verifye kòd la (yon kòd aktivasyon sèvi yon sèl fwa ; yon kòd SMS oswa imèl bon pandan 15 minit). Ou ka kite kaz la vid tou : administratè a ap valide kont ou.'],
        ['« Trop de codes incorrects »', 'Tann 10 minit anvan ou eseye ankò, oswa kontakte administratè a.'],
        ['« Kont sispann / Compte suspendu » apre koneksyon an', 'Klike sou kadna ki agòch adrès sit la, mete <b>Position</b> sou <b>Autoriser</b>, epi klike sou <b>« Eseye ankò / Réessayer »</b>.'],
        ['Ou bliye modpas ou', 'Kontakte administratè a : l ap ba ou yon nouvo modpas.']],
      fin: 'Kenbe modpas ou pou ou : pa bay pèsonn li, menm yon kolèg.',
      go: 'Kreye kont mwen kounye a', imp: 'Enprime gid la', fermer: 'Fèmen gid la', etape: 'Etap'
    }
  };
  function article(l) {
    var t = T[l], h = '<article class="gdA" lang="' + (l === 'kr' ? 'ht' : 'fr') + '" data-l="' + l + '">' +
      '<header class="gdImp"><b>' + t.titre + '</b><span>' + t.sous + '</span></header>' +
      '<h3>' + t.qui + '</h3><div class="gdQui"><p class="ok">' + t.quiDir + '</p><p>' + t.quiAutres + '</p></div>' +
      '<h3>' + t.avant + '</h3><ul class="gdL">' + t.avantL.map(function (x) { return '<li>' + x + '</li>'; }).join('') + '</ul>' +
      '<h3>' + t.etapes + '</h3><ol class="gdE">';
    t.E.forEach(function (e, i) {
      h += '<li><div class="gdN"><span>' + t.etape + '</span><b>' + (i + 1) + '</b></div><div class="gdT"><h4>' + e[0] + '</h4><p>' + e[1] + '</p>' +
        (e[2] ? '<img src="' + IMG + e[2] + '" alt="' + e[3] + '" loading="lazy">' : '<div class="gdPos" aria-hidden="true"><span>localhost</span> veut connaître votre position <i>Bloquer</i><i class="o">Autoriser</i></div>') + '</div></li>';
    });
    h += '</ol><h3>' + t.suite + '</h3><ol class="gdL n">' + t.suiteL.map(function (x) { return '<li>' + x + '</li>'; }).join('') + '</ol>' +
      '<h3>' + t.pb + '</h3><table class="gdP"><thead><tr><th>' + t.pbT[0] + '</th><th>' + t.pbT[1] + '</th></tr></thead><tbody>' +
      t.P.map(function (r) { return '<tr><td>' + r[0] + '</td><td>' + r[1] + '</td></tr>'; }).join('') + '</tbody></table>' +
      '<p class="gdFin">' + t.fin + '</p></article>';
    return h;
  }
  /* page de couverture (bilingue) : en tête du guide à l'écran, première page à l'impression */
  function couverture() {
    return '<section class="gdCouv" aria-label="Page de couverture">' +
      '<div class="gdCvHaut"><span>République d\'Haïti</span><span>Repiblik Dayiti</span></div>' +
      '<div class="gdCvCentre">' +
        '<img class="gdCvLogo" src="' + IMG + 'logo_menfp.jpg" alt="Logo du Ministère de l\'Éducation Nationale et de la Formation Professionnelle (MENFP)">' +
        '<p class="gdCvMin">Ministère de l\'Éducation Nationale et de la Formation Professionnelle</p>' +
        '<div class="gdCvDir">' +
          '<div><b>DGS</b><span>Direction du Génie Scolaire</span><small>Grille d\'évaluation des établissements scolaires</small></div>' +
          '<div><b>DEF</b><span>Direction de l\'Enseignement Fondamental</span><small>Grille nationale de diagnostic initial · 101 écoles EFACAP</small></div>' +
        '</div>' +
        '<div class="gdCvTitre"><h1>Guide : créer un compte</h1><p class="kr">Gid : kreye yon kont</p></div>' +
        '<p class="gdCvSous">Plateforme DGS / DEF · à l\'intention des directeurs et directrices d\'école<br><i>Platfòm DGS / DEF · pou direktè ak direktris lekòl yo</i></p>' +
        '<ul class="gdCvSom"><li><span>1</span>Français</li><li><span>2</span>Kreyòl ayisyen</li></ul>' +
      '</div>' +
      '<div class="gdCvBas"><span>MENFP · DGS / DEF</span><span>Édition décembre 2026</span></div>' +
    '</section>';
  }
  var box = null, lang = 'fr', avant = null;
  function construire() {
    box = document.createElement('div');
    box.id = 'guideCompte'; box.className = 'gdOv'; box.hidden = true; box.setAttribute('data-notr', '');
    box.setAttribute('role', 'dialog'); box.setAttribute('aria-modal', 'true'); box.setAttribute('aria-labelledby', 'gdTitre');
    box.innerHTML = '<div class="gdB"><div class="gdH"><div><h2 id="gdTitre"></h2><p id="gdSous"></p></div>' +
      '<div class="gdOng" role="tablist"><button type="button" role="tab" data-l="fr">Français</button><button type="button" role="tab" data-l="kr">Kreyòl ayisyen</button></div>' +
      '<button type="button" class="gdX" aria-label="Fermer le guide"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button></div>' +
      '<div class="gdC" tabindex="0">' + couverture() + article('fr') + article('kr') + '</div>' +
      '<div class="gdPied"><button type="button" class="gdImpB"></button><button type="button" class="gdGo"></button></div></div>';
    document.body.appendChild(box);
    box.querySelectorAll('.gdOng button').forEach(function (b) { b.addEventListener('click', function () { langue(b.getAttribute('data-l')); }); });
    box.querySelector('.gdX').addEventListener('click', fermer);
    box.addEventListener('click', function (e) { if (e.target === box) fermer(); });
    box.addEventListener('keydown', function (e) { if (e.key === 'Escape') fermer(); });
    box.querySelector('.gdImpB').addEventListener('click', function () { document.body.classList.add('gdPrint'); window.print(); });
    window.addEventListener('afterprint', function () { document.body.classList.remove('gdPrint'); });
    box.querySelector('.gdGo').addEventListener('click', function () { fermer(); var c = document.getElementById('lgCree'); if (c) c.click(); });
  }
  function langue(l) {
    lang = l === 'kr' ? 'kr' : 'fr'; var t = T[lang];
    box.querySelectorAll('.gdA').forEach(function (a) { a.hidden = a.getAttribute('data-l') !== lang; });
    box.querySelectorAll('.gdOng button').forEach(function (b) { b.setAttribute('aria-selected', b.getAttribute('data-l') === lang ? 'true' : 'false'); });
    box.querySelector('#gdTitre').textContent = t.titre; box.querySelector('#gdSous').textContent = t.sous;
    box.querySelector('.gdImpB').textContent = t.imp; box.querySelector('.gdGo').textContent = t.go;
    box.querySelector('.gdX').setAttribute('aria-label', t.fermer);
    box.querySelector('.gdC').scrollTop = 0;
  }
  function ouvrir() {
    if (!box) construire();
    avant = document.activeElement;
    var l = 'fr'; try { l = (window.I18N && I18N.langue && I18N.langue()) || 'fr'; } catch (x) { }
    langue(l); box.hidden = false; document.body.classList.add('gdOuvert');
    // depuis la création de compte, le bouton du bas ramène simplement à l'étape en cours
    var enIns = document.getElementById('insF') && !document.getElementById('insF').hidden;
    box.querySelector('.gdGo').hidden = enIns;
    setTimeout(function () { box.querySelector('.gdX').focus(); }, 0);
  }
  function fermer() {
    if (!box || box.hidden) return;
    box.hidden = true; document.body.classList.remove('gdOuvert');
    if (avant && avant.focus) try { avant.focus(); } catch (x) { }
  }
  window.DGS_GUIDE = { ouvrir: ouvrir, fermer: fermer };
})();
