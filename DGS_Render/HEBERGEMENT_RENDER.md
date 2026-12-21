# Mettre la plateforme DGS / DEF en ligne sur Render

Render ne lit pas un fichier zip : il prend le projet dans un **dépôt GitHub**. Les étapes sont donc :
1) mettre ce dossier sur GitHub, 2) dire à Render de lire le fichier `render.yaml`.

## Ce que Render va créer (fichier `render.yaml`)

| Service | Rôle | Plan |
|---|---|---|
| `dgs-def` | le site (PHP 8.2 + Apache, dans Docker) | **free** possible : il s'endort après 15 min sans visite et met environ 1 minute à se réveiller |
| `dgs-base` | la base MariaDB (comme XAMPP), privée, avec un disque de 1 Go | **payant** (`0.5c-512mb` + disque) : un disque n'existe pas en gratuit, et sans disque les données seraient perdues |

Les mots de passe de la base sont **créés par Render** et transmis au site automatiquement. Personne n'a à les écrire.

## Étape 1 - Mettre le dossier sur GitHub

1. Sur github.com : **New repository** → nom `dgs-def` → cochez **Private** (privé) → **Create repository**.
2. Sur la page du dépôt vide : **uploading an existing file**.
3. Ouvrez le dossier dézippé `DGS_Render`, sélectionnez **tout son contenu** (Dockerfile, render.yaml, dossiers dgs, render, build…) et glissez-le dans la page. GitHub accepte 100 fichiers par envoi : s'il refuse, envoyez d'abord les fichiers et le dossier `render`, puis le dossier `dgs` en une ou deux fois.
4. En bas : **Commit changes**.

Important : `Dockerfile` et `render.yaml` doivent être **à la racine** du dépôt (pas dans un sous-dossier).

## Étape 2 - Créer les services sur Render

1. Sur dashboard.render.com : **New** → **Blueprint**.
2. Connectez votre compte GitHub si Render le demande, puis choisissez le dépôt `dgs-def`.
3. Render lit `render.yaml` et affiche les 2 services `dgs-def` et `dgs-base`. Cliquez **Apply** (ou **Deploy Blueprint**).
4. Attendez 5 à 10 minutes. Dans **dgs-def** → **Logs**, vous devez voir :
   `[DGS] Base vide : création des tables` puis `[DGS] Tables créées.`
5. L'adresse du site est affichée en haut de **dgs-def** (ex. `https://dgs-def.onrender.com`). La plateforme est à **/dgs/** (l'adresse racine y renvoie toute seule).

## Étape 3 - Première connexion

- Compte **superadmin** avec son mot de passe de départ (celui de l'installation XAMPP) : la plateforme **oblige à le changer** tout de suite. Choisissez un mot de passe fort (12 caractères au moins pour l'administrateur).
- Les écoles de démonstration ne sont **pas** ajoutées. Pour les avoir : **dgs-def → Environment →** `DGS_DEMO` = `1` → **Save** (le site redémarre et les ajoute une fois). Remettez `0` ensuite. Ne le faites pas sur la base de production.

## Mettre à jour plus tard

Remplacez les fichiers dans le dépôt GitHub (Add file → Upload files) : Render redéploie le site tout seul. **La base n'est jamais effacée** : les tables ne sont créées que si la base est vide, et les nouvelles colonnes s'ajoutent toutes seules à la première connexion.

## Réglages (dgs-def → Environment)

| Variable | Valeur |
|---|---|
| `DGS_DEMO` | `1` = ajouter les 12 écoles de démonstration (une seule fois) |
| `POSITION_OBLIGATOIRE` | `1` / `0` |
| `GOOGLE_MAPS_CLE` | clé Google Maps (facultatif) |
| `EMAIL_MODE`, `SMTP_HOTE`, `SMTP_PORT`, `SMTP_UTILISATEUR`, `SMTP_MOT_DE_PASSE`, `SMTP_EXPEDITEUR` | envoi des codes par e-mail (`EMAIL_MODE` = `smtp`) |
| `SMS_FOURNISSEUR`, `TWILIO_SID`, `TWILIO_JETON`, `TWILIO_NUMERO` | envoi par SMS (`SMS_FOURNISSEUR` = `twilio`) |

Les mots de passe et clés se mettent **seulement** dans Render (Environment), jamais dans les fichiers du dépôt.

## Base de données chez un autre hébergeur (au lieu de `dgs-base`)

Si vous ne voulez pas payer le disque Render, vous pouvez utiliser une base MySQL / MariaDB en ligne ailleurs.
Supprimez le bloc `dgs-base` de `render.yaml`, puis dans **dgs-def → Environment** mettez :
`DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` (et `DB_SSL` = `1` si l'hébergeur exige SSL).
Le site crée les tables tout seul au premier démarrage si la base est vide.

## Sauvegarde

- Render fait une copie quotidienne du disque de `dgs-base` (onglet **Disks** → snapshots).
- La copie vers Supabase (`outils/sync_supabase.php`) fonctionne aussi : remplissez les variables `SUPABASE_*`.

## Bon à savoir

- **Gratuit = endormi** : le premier visiteur après 15 minutes d'inactivité attend environ 1 minute. Pour un usage réel par les agents, passez `dgs-def` sur un plan payant (il ne s'endort plus).
- La **géolocalisation** demande HTTPS : Render le fournit, donc elle fonctionne.
- Les outils Windows (`.bat`) du dossier `outils` servent pour XAMPP, pas pour Render.

---

## Kreyòl - an kout

1. Mete dosye a sou **GitHub** (depo prive), `Dockerfile` ak `render.yaml` dwe nan rasin depo a.
2. Sou **Render** : New → **Blueprint** → chwazi depo a → **Apply**. Render kreye sit la (`dgs-def`) ak baz done a (`dgs-base`).
3. Baz done a bezwen yon **plan peye** (disk), sinon done yo ap pèdi. Sit la ka rete gratis, men l ap dòmi apre 15 minit.
4. Premye koneksyon : **superadmin** ak modpas depa a → platfòm nan ap fòse w chanje l.
5. Pou mete ajou : chanje fichye yo sou GitHub, Render ap redeplwaye pou kont li, **baz done a pa janm efase**.
