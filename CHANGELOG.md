# Historique des versions de Graph'in SEO Bridge

Chaque nouvelle version s'ajoute en haut de ce fichier. Pour publier :
changer le numéro dans l'en-tête du fichier principal (Version: et la constante),
ajouter une entrée ici, puis Commit et Push dans GitHub Desktop.

## 0.7.0 (2026-11-09)

Nouveau module Cache navigateur (éteint par défaut, bouton dans Réglages → SEO Bridge).
- Bloc .htaccess (Apache) : Cache-Control sur les images (6 mois), polices (1 an), CSS et JS (30 jours). Retiré à la désactivation de l'option ou de l'extension.
- Pages publiques des visiteurs anonymes (jamais connecté, recherche, 404, flux, aperçu, page protégée, cookies WooCommerce ou commentaire) : Cache-Control « max-age=0, must-revalidate » et ETag (empreinte du HTML). Si la page n'a pas changé, réponse 304 sans corps. Aucune page périmée. L'ETag fait passer le test « en-tête de cache client » de Santé du site (le cœur exige max-age supérieur à 0, un ETag suffit).
- Ce n'est pas un cache de pages : le test « extension de cache de pages » reste signalé.

## 0.6.1 (2026-10-26)

- Mode autonome : article:modified_time aussi sur la page d'accueil, comme Yoast.

## 0.6.0 (2026-10-26)

Mode autonome : SEO Bridge peut remplacer entièrement Yoast SEO ou Rank Math.
- Éteint par défaut : sans action, le site garde le comportement de la 0.5.0.
- Une fois activé (Réglages → SEO Bridge, ou API /meta/settings) : titre « Titre - Nom du site » comme Yoast, canonical, balises robots, Open Graph complet, graphe Schema (WebSite, Organization, WebPage, ImageObject, BreadcrumbList).
- Import depuis Yoast (bouton ou API /meta/import-yoast) : réglages, logo, réseaux sociaux, image par défaut, et valeurs de chaque page dans les champs du module Meta (seules celles qui diffèrent de l'automatique).
- Sitemaps du core : anciennes adresses Yoast et Rank Math redirigées en 301, sitemap des auteurs retiré. Pages de fichiers joints redirigées vers le fichier, pages auteurs en noindex.
- Coupe toutes les sorties de Yoast / Rank Math et remet la balise title du thème ; coupe la balise robots d'Enfold.
- Titre SEO : jusqu'à 200 caractères enregistrés (le compteur vise toujours 60).
- Reprise automatique des valeurs d'une 0.5.0 provisoire installée sur un site client (clés _graphin_seo_*).

## 0.5.0 (2026-10-22)

Nouveau module Meta : balise title, meta description, Open Graph et Twitter Card.
- Encadré « SEO Graph'in » dans l'éditeur de chaque contenu (titre, description, image de partage), avec compteurs et aperçu Google.
- Valeurs automatiques quand rien n'est saisi : titre du contenu, extrait ou début du texte, image à la une, image de partage par défaut (Réglages → SEO Bridge).
- API : /meta, /meta/<id>, /meta/bulk, /meta/default-image.
- Priorité sur Yoast SEO et Rank Math pour ces balises quand ils sont actifs.

## 0.4.0 (2026-07-09)

Version de référence importée dans GitHub depuis le dossier A WEB.
