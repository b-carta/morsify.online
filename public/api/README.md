# Classement du défi du jour : installation sur IONOS

1. Dans IONOS, ouvre ton contrat « Hébergement Web Plus » > « Bases de données » > « Créer une base de données ».
   Choisis MySQL (offre Standard). Note les 4 informations : nom d'hôte, nom de la base, utilisateur, mot de passe.
2. Ouvre `config.php` (clic droit > ouvrir avec le Bloc-notes) et remplace les 4 valeurs « REMPLACE_PAR_… ».
   Garde les apostrophes autour de chaque valeur. Enregistre.
3. Dans IONOS > « SFTP » > « Configurer » : crée un utilisateur SFTP, puis connecte-toi avec FileZilla.
4. Dans le dossier auquel morsify.online est connecté (là où se trouve déjà index.html), envoie :
   le dossier `api` entier, `index.html` et `fr/index.html`.
5. Dans IONOS > « PHP » > « Administrer » : vérifie que PHP 8.x est actif pour morsify.online.
6. Teste : ouvre https://morsify.online/api/daily.php?action=ping
   Tu dois voir : {"ok":true,"db":true,...}
   - {"ok":false,"error":"not_configured"} : config.php n'est pas rempli.
   - {"ok":false,"error":"server"} : l'hôte, le nom, l'utilisateur ou le mot de passe est faux.
7. Joue au défi du jour : le classement s'affiche sous ton temps.

# Connexion avec Google (comptes)

Fichiers : `auth.php`, `auth_lib.php`, `auth_config.php` (à envoyer dans le même dossier `api`, **sans écraser `config.php`**).
Les tables `users` et `sessions` se créent toutes seules au premier appel.

1. Va sur https://console.cloud.google.com et crée un projet (nom : Morsify).
2. Configure l'écran de consentement OAuth (« Google Auth Platform » ou « APIs et services > Écran de consentement OAuth »,
   le nom du menu change parfois) : type « Externe », nom de l'appli Morsify, ton e-mail d'assistance,
   domaine autorisé morsify.online. Garde les autorisations de base (e-mail, profil, openid).
   Publie l'appli (« passer en production »), sinon seuls les « utilisateurs de test » que tu ajoutes peuvent se connecter.
3. « Identifiants > Créer des identifiants > ID client OAuth » : type « Application Web ».
   Dans « Origines JavaScript autorisées », ajoute https://morsify.online (et https://www.morsify.online si ton site répond aussi avec www).
   Pas besoin d'URI de redirection.
4. Copie l'ID client (il se termine par .apps.googleusercontent.com) et colle-le dans `auth_config.php`
   à la place des guillemets vides de `'google_client_id' => ''`.
5. Teste : https://morsify.online/api/auth.php?action=me doit afficher {"ok":true,"user":null,"clientId":"…"}.
   Sur le site, un bouton « Connexion » apparaît en haut ; clique dessus puis sur le bouton Google.

Les données gardées : l'identifiant Google (sub), le pseudo (prénom par défaut) et les dates de connexion.
Pas d'e-mail ni de photo. Le compte et ses temps se suppriment depuis la page Compte du site.
