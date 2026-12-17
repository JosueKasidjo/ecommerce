# Notifications système

L’application utilise le standard Web Push. Les notifications peuvent apparaître dans le centre de notifications du navigateur ou de l’application installée, y compris lorsque la page est fermée.

## Configuration du serveur

1. Installer les dépendances depuis la racine du projet :

   ```powershell
   C:\xampp\php\php.exe -d extension=zip composer.phar install
   ```

   Si Composer n’est pas encore présent, téléchargez `composer.phar` depuis le site officiel de Composer.

2. Générer une paire de clés VAPID :

   ```powershell
   $env:OPENSSL_CONF = 'C:\xampp\php\extras\ssl\openssl.cnf'
   & 'C:\xampp\php\php.exe' generate_push_keys.php | Set-Content -Encoding ASCII push_config.php
   ```

3. Dans `push_config.php`, remplacer `https://localhost` par l’URL HTTPS du site ou une adresse de contact valide. Garder le fichier et la clé privée hors du contrôle de version. La clé publique est envoyée au navigateur ; la clé privée ne l’est jamais.

4. Servir le site en HTTPS. `http://localhost` est accepté par les navigateurs pour le développement local ; un accès par adresse IP ou domaine nécessite un certificat HTTPS valide. Le serveur doit aussi pouvoir joindre les services de push en HTTPS.

5. Ouvrir le site dans le navigateur ou l’installer depuis le menu du navigateur (**Installer l’application** / **Ajouter à l’écran d’accueil**). Se connecter, choisir **Activer** dans le panneau Notifications de l’appareil, puis accepter la demande du navigateur et du système. Le bouton **Tester** vérifie ensuite l’envoi jusqu’à l’appareil.

## Événements envoyés

- Nouvelle commande boutique : administrateurs, gestionnaires et équipe de la succursale concernée ; le client reçoit aussi la confirmation sur son compte.
- Vente directe ou en gros : administrateurs, gestionnaires et équipe de la succursale.
- Changement de statut : uniquement le client propriétaire de la commande.
- Stock sous le seuil configuré : administrateurs, gestionnaires et équipe concernée. Une seule alerte est envoyée tant que le stock reste sous le seuil ; une remontée au-dessus du seuil réarme l’alerte.
- Transfert : administrateurs, gestionnaires et équipe de la succursale destinataire.

Les nouveaux abonnements sont enregistrés dans MySQL. Les anciennes installations créent automatiquement les tables nécessaires au premier accès à la configuration Push.
