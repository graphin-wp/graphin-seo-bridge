# Historique des versions de Graph'in SEO Bridge

Chaque nouvelle version s'ajoute en haut de ce fichier. Pour publier :
changer le numéro dans l'en-tête du fichier principal (Version: et la constante),
ajouter une entrée ici, puis Commit et Push dans GitHub Desktop.

## 0.5.0 (2026-10-22)

Nouveau module Meta : balise title, meta description, Open Graph et Twitter Card.
- Encadré « SEO Graph'in » dans l'éditeur de chaque contenu (titre, description, image de partage), avec compteurs et aperçu Google.
- Valeurs automatiques quand rien n'est saisi : titre du contenu, extrait ou début du texte, image à la une, image de partage par défaut (Réglages → SEO Bridge).
- API : /meta, /meta/<id>, /meta/bulk, /meta/default-image.
- Priorité sur Yoast SEO et Rank Math pour ces balises quand ils sont actifs.

## 0.4.0 (2026-07-09)

Version de référence importée dans GitHub depuis le dossier A WEB.
