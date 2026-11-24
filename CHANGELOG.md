# Historique des versions de Graph'in SEO Bridge

Chaque nouvelle version s'ajoute en haut de ce fichier. Pour publier :
changer le numéro dans l'en-tête du fichier principal (Version: et la constante),
ajouter une entrée ici, puis Commit et Push dans GitHub Desktop.

## 0.9.0 (2026-11-23)

Graphe Schema du mode autonome complété sur les articles et les archives, comme le faisait Yoast. Cas de départ : cabinet-marque-ouest.com, où le passage de Yoast à SEO Bridge avait fait perdre Article, Person, CollectionPage et le fil d'Ariane des catégories.
- Articles : nouveau nœud `Article` (titre, dates de publication et de modification, image principale, étiquettes en `keywords`, catégories en `articleSection`, page en `mainEntityOfPage`, organisation en `publisher`) et nœud `Person` pour l'auteur. Son `@id` est calculé comme chez Yoast : l'auteur garde le même identifiant après le changement d'extension.
- Nom de l'auteur : nom affiché, sinon prénom et nom du profil. Un nom affiché qui reprend l'identifiant de connexion ou une adresse e-mail n'est jamais publié ; sans autre nom, l'article est signé par l'organisation. La biographie et le site web du profil sont repris (`description`, `sameAs`). L'adresse de la page auteur n'est donnée que si les pages auteurs sont indexables.
- Archives (catégories, étiquettes, autres taxonomies, archives de types de contenus) : nœuds `CollectionPage` et `BreadcrumbList`, avec la description du terme et les catégories parentes dans le fil d'Ariane. Avant, ces pages n'avaient que WebSite et Organization.
- La page des articles, la page Boutique de WooCommerce et l'accueil qui liste les articles deviennent aussi des `CollectionPage`.
- La description des archives vient de la même fonction pour la balise meta et pour le graphe (`GSB_Meta::term_auto_description()`).
- Agent-Ready en mode complément voit l'`Article` de SEO Bridge et n'ajoute plus le sien : un seul article par page, relié à son auteur, à l'organisation et à la page.

## 0.8.1 (2026-11-17)

Page Boutique de WooCommerce prise en compte.
- WooCommerce sert la page Boutique comme une archive de produits : SEO Bridge ne la voyait pas comme un contenu et ignorait ses réglages. Titre SEO, description, noindex, blocs JSON-LD et canonique saisis sur la page Boutique sont maintenant appliqués sur `/boutique/` (et sur ses pages numérotées pour le canonique).
- Rien ne change sur les autres pages ni sur les sites sans WooCommerce.

## 0.8.0 (2026-11-10)

Fiche d'identité du site commune aux extensions Graph'in (Réglages → Identité du site).
- Nom du site, description, organisation, logo, profils sameAs et page Facebook viennent de la fiche, qui se remplit seule : saisie manuelle, puis Yoast ou Rank Math (lus même désactivés), puis WordPress et le thème (logo, icônes sociales d'Enfold), puis fouille du site (mentions légales, page contact, pied de page de l'accueil).
- Les valeurs déjà saisies dans SEO Bridge deviennent des saisies de la fiche à la mise à jour : rien ne change dans les balises publiées.
- Graphe Schema, nœud Organization : raison sociale (legalName), SIRET (identifier), TVA (vatID), adresse, téléphone et e-mail quand ils sont connus.
- L'API REST `/meta/settings` garde ses clés (`site_name`, `org_name`, `same_as`…) : elles lisent et écrivent les saisies de la fiche (vide = automatique, comme avant). La fiche complète, valeurs automatiques comprises, est ajoutée en lecture sous `identity`.
- Le slogan posé par défaut par WordPress (« Un site utilisant WordPress ») n'est plus pris pour une description.
- Import Yoast : nom, organisation, logo et profils sont figés en saisie dans les champs encore vides, pour survivre à une suppression de Yoast avec effacement de ses données.
- Enfold : sa balise `<meta name="robots">` est coupée dans tous les modes, plus seulement en mode autonome. Elle s'ajoutait à celle de WordPress sur les sites où SEO Bridge relaie Yoast ou Rank Math.

## 0.7.0 (2026-11-09)

Nouveau module Cache navigateur (éteint par défaut, bouton dans Réglages → SEO Bridge).
- Bloc .htaccess (Apache) : Cache-Control sur les images (6 mois), polices (1 an), CSS et JS (30 jours). Retiré à la désactivation de l'option ou de l'extension.
- Pages publiques des visiteurs anonymes (jamais connecté, recherche, 404, flux, aperçu, page protégée, cookies WooCommerce ou commentaire) : Cache-Control « max-age=0, must-revalidate » et ETag (empreinte du HTML). Si la page n'a pas changé, réponse 304 sans corps. Aucune page périmée. L'ETag fait passer le test « en-tête de cache client » de Santé du site (le cœur exige max-age supérieur à 0, un ETag suffit).
- Ce n'est pas un cache de pages : le test « extension de cache de pages » reste signalé.

## 0.6.4 (2026-10-28)

- Correctif majeur, mode normal : avec Yoast actif, les pages partaient
  **sans aucune balise `<title>`**. `GSB_Meta::silence_competitors()` retire
  le `Title_Presenter` de Yoast, mais `print_head()` n'imprime pas de titre ;
  le thème, lui, avait déjà renoncé au sien en détectant Yoast. Le garde-fou
  ajouté en 0.6.3 ne couvrait que le mode autonome, or c'est le mode normal
  qui est en service sur les sites. Les deux chemins passent désormais par
  `GSB_Helpers::ensure_core_title_tag()`.
- Rank Math est volontairement laissé de côté : il continue d'imprimer sa
  propre balise, filtrée par `rank_math_title()`, un garde-fou y ferait
  doublon.

## 0.6.3 (2026-10-28)

- Correctif majeur : en mode autonome avec Yoast ou Rank Math encore actif,
  les pages partaient **sans aucune balise `<title>`**. `silence_others()`
  coupe la sortie de l'extension concurrente, qui imprimait le titre, et le
  thème avait déjà renoncé à imprimer le sien en détectant cette extension.
  La reprise de la balise du core était conditionnée à
  `current_theme_supports('title-tag')`, qu'Enfold ne déclare pas. Le support
  est désormais ajouté au besoin, et uniquement quand une extension
  concurrente vient d'être réduite au silence, pour ne pas créer de doublon
  sur un thème qui imprime encore la sienne.

## 0.6.2 (2026-10-28)

- Correctif : la page Réglages → SEO Bridge ne répondait plus sur les sites
  chargés en métadonnées (Enfold, Yoast, 10Web). Le compteur « Contenus avec
  meta saisies » lançait un `meta_query` en `relation => OR` sur trois clés,
  soit trois LEFT JOIN sur `wp_postmeta` et un `DISTINCT` : le produit croisé
  rendait la requête interminable et le serveur coupait la page avant le
  moindre octet. Les quatre compteurs passent par une requête `$wpdb` indexée
  sur `meta_key`.
- Même correctif pour `GSB_Noindex::noindexed_ids()`, appelée à chaque
  génération du sitemap Yoast.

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
- Reprise automatique des valeurs d'une 0.5.0 provisoire installée sur Bertaud TP (clés _graphin_seo_*).

## 0.5.0 (2026-10-22)

Nouveau module Meta : balise title, meta description, Open Graph et Twitter Card.
- Encadré « SEO Graph'in » dans l'éditeur de chaque contenu (titre, description, image de partage), avec compteurs et aperçu Google.
- Valeurs automatiques quand rien n'est saisi : titre du contenu, extrait ou début du texte, image à la une, image de partage par défaut (Réglages → SEO Bridge).
- API : /meta, /meta/<id>, /meta/bulk, /meta/default-image.
- Priorité sur Yoast SEO et Rank Math pour ces balises quand ils sont actifs.

## 0.4.0 (2026-07-09)

Version de référence importée dans GitHub depuis le dossier A WEB.
