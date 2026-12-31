# ABB SOLUTION — Vercel / Supabase et XAMPP / MySQL

Le dépôt contient deux backends différents :

- **Vercel** exécute l'API Node.js dans `api/*.js`, qui utilise Supabase.
- **XAMPP local** exécute l'API PHP dans `api/*.php`, qui utilise MySQL.

Le fichier `database/schema.sql` est le schéma MySQL pour XAMPP. Il ne peut pas être importé dans Supabase. Pour l'administration sur Vercel, le projet Supabase doit déjà contenir les tables et fonctions PostgreSQL utilisées par l'API.

## Corriger l'erreur de connexion sur Vercel

L'API admin Vercel requiert ces variables dans **Vercel → Project → Settings → Environment Variables** :

| Variable | Valeur |
| --- | --- |
| `SUPABASE_URL` | URL du projet Supabase, par exemple `https://xxxx.supabase.co` |
| `SUPABASE_ANON_KEY` | Clé publique (anon/publishable) du projet |
| `SUPABASE_SERVICE_ROLE_KEY` | Clé secrète service-role du projet |

Ajoutez-les à l'environnement **Production**, puis redéployez le projet Vercel. Ne mettez jamais la clé `SUPABASE_SERVICE_ROLE_KEY` dans le code, dans une variable publique (`NEXT_PUBLIC_*`) ni dans un message ou une capture d'écran. `RATE_LIMIT_SECRET` est facultative; si elle n'est pas définie, l'API utilise la clé service-role pour calculer les limites de tentatives.

Initialisez aussi le projet Supabase :

1. Dans **Supabase → SQL Editor**, exécutez [`database/supabase-schema.sql`](./database/supabase-schema.sql). Ce script crée les tables et fonctions utilisées par l'API ainsi que le bucket privé des documents.
2. Dans **Supabase → Authentication → Users**, créez l'utilisateur administrateur avec son adresse e-mail et son mot de passe, puis confirmez son e-mail.
3. Dans **Supabase → SQL Editor**, donnez-lui le rôle admin en remplaçant l'adresse ci-dessous :

   ```sql
   UPDATE public.profiles
   SET role = 'admin'
   WHERE lower(email) = lower('votre-adresse-admin@example.com');
   ```

4. Après avoir renseigné les trois variables Vercel ci-dessus, redéployez le site.

Les identifiants MySQL/XAMPP et `api/setup.php` ne configurent pas l'authentification sur Vercel.

Si l'erreur 503 persiste après le redéploiement, consultez **Vercel → Deployments → Functions → Logs** pour l'appel `api/admin/[...path]`. Vérifiez notamment que les trois variables sont définies pour Production, que l'URL et les clés viennent du même projet Supabase et que la fonction `consume_submission_limit` ainsi que le schéma Supabase requis existent.

## Installation locale

1. Installez XAMPP avec Apache et MySQL.
2. Placez ce dossier dans `C:\xampp\htdocs\abb-solution-vercel`.
3. Démarrez Apache et MySQL depuis le panneau XAMPP.
4. Ouvrez [phpMyAdmin](http://localhost/phpmyadmin).
5. Importez `database/schema.sql`.
6. Ouvrez `http://localhost/abb-solution-vercel/api/setup.php`.
7. Créez le premier compte administrateur avec un mot de passe d'au moins 12 caractères.
8. Ouvrez `http://localhost/abb-solution-vercel/admin.html`.

## Configuration MySQL

La configuration par défaut correspond à une installation XAMPP standard :

- hôte : `127.0.0.1`
- port : `3306`
- base : `abb_solution`
- utilisateur : `root`
- mot de passe : vide

Pour utiliser d'autres identifiants, créez des variables d'environnement Windows `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER` et `DB_PASS`, puis redémarrez Apache.

## Courriels et réinitialisation du mot de passe administrateur

Les courriels, y compris les liens de récupération, sont envoyés via Resend. Créez une clé API Resend et vérifiez le domaine utilisé comme expéditeur. Dans PowerShell, définissez les variables avant de démarrer le serveur PHP :

```powershell
$env:RESEND_API_KEY = 're_votre_cle_api'
$env:EMAIL_FROM = 'ABB SOLUTION <noreply@votre-domaine-verifie.com>'
$env:EMAIL_TO = 'abbsolution.contact@gmail.com'
$env:NOTIFY_CLIENT_STATUS = 'true'
$env:SITE_URL = 'http://localhost:8000'
& 'C:\xampp\php\php.exe' -S localhost:8000 -t 'C:\xampp\htdocs\abb-solution-vercel' 'C:\xampp\htdocs\abb-solution-vercel\router.php'
```

Remplacez les chemins si le projet est ailleurs. `RESEND_API_KEY` et `EMAIL_FROM` activent les courriels; `EMAIL_TO` reçoit les nouvelles demandes et `NOTIFY_CLIENT_STATUS=true` active les notifications client après changement de statut. Resend exige un expéditeur autorisé (vérifiez votre domaine dans Resend). `SITE_URL` doit être l'URL de base utilisée pour ouvrir le site; en production, utilisez son URL HTTPS réelle. Le lien de récupération expire après une heure et ne peut être utilisé qu'une seule fois. La première demande crée automatiquement les tables nécessaires; elles sont aussi incluses dans `database/schema.sql`.

Si l'envoi du courriel n'est pas configuré, la réinitialisation manuelle reste possible. Générez un hash avec PHP, en remplaçant le mot de passe par le nouveau (12 caractères minimum) :

```powershell
& 'C:\xampp\php\php.exe' -r "echo password_hash('VotreNouveauMotDePasse', PASSWORD_DEFAULT), PHP_EOL;"
```

Dans phpMyAdmin, ouvrez la base `abb_solution`, l'onglet SQL, puis exécutez la requête en remplaçant le hash et l'adresse e-mail :

```sql
UPDATE profiles
SET password_hash = 'COLLEZ_LE_HASH_ICI'
WHERE email = 'votre-email-admin@example.com' AND role = 'admin';
```

Dans l’espace Admin Vercel, les nouvelles demandes restent enregistrées avant toute tentative d’envoi d’e-mail. Si l’administrateur est connecté, le panneau vérifie les nouvelles demandes toutes les 15 secondes et affiche une alerte avec un accès direct à la demande. Les e-mails nécessitent toujours la configuration Resend ci-dessus.

## Structure

- `index.html` : site public et formulaire de demande.
- `admin.html` : tableau de bord administrateur.
- `api/index.php` : soumission publique, authentification et routes admin.
- `api/download.php` : téléchargement sécurisé des pièces jointes.
- `api/setup.php` : création du premier administrateur.
- `database/schema.sql` : tables MySQL pour phpMyAdmin.
- `uploads/requests/` : stockage local des documents.

Dans l'espace **Clients**, supprimer un client efface également ses demandes, notes, historiques, notifications et pièces jointes. Une confirmation est demandée avant cette suppression définitive.

Les sessions administrateur sont stockées côté serveur via PHP. Les mots de passe sont hachés avec `password_hash()`. Les fichiers ne sont téléchargeables qu'après authentification.
