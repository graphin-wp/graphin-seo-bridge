# Historique des versions de Graph'in SEO Bridge

Chaque nouvelle version s'ajoute en haut de ce fichier. Pour publier :
changer le numéro dans l'en-tête du fichier principal (Version: et la constante),
ajouter une entrée ici, puis Commit et Push dans GitHub Desktop.

## 0.10.2 (2026-12-10)

Correction du canonical de l'accueil dans les langues autres que la langue par défaut.

- Avec une page d'accueil statique traduite (Polylang, WPML), le canonical et `og:url` de l'accueil de chaque traduction pointaient vers l'accueil de la langue par défaut (`home_url('/')`). Ils utilisent maintenant le permalien de la page d'accueil de la langue en cours. Cas relevé sur loiresecrets.com : `/fr/accueil/` avait pour canonical `/`.
- Accueil qui liste les articles : inchangé.

## 0.10.1 (2026-12-07)

Mises à jour automatiques depuis les releases GitHub.

- Nouvelle classe `includes/class-graphin-gh-updater.php`, la même que dans Graph'in Code, Object Cache, Mailer et WP Agent : l'extension propose ses nouvelles versions à WordPress, vérifie l'empreinte SHA-256 du zip avant de l'installer, et l'installe seule 24 h après la publication de la release.
- Arrêt des installations automatiques : `define( 'GRAPHIN_AUTOUPDATE', false );` dans `wp-config.php`, ou le filtre `graphin_updater_auto`. Le bouton manuel reste disponible.
- Aucun changement des balises, du graphe Schema ni de l'API REST.
- Tests : `php tests/test-updater.php` (sans WordPress).

## 0.10.0 (2026-11-26)

Auteur unique, profil Person complet, FAQPage dans le graphe, cohérence d'hôte et contrôle des blocs JSON-LD tiers. Cas de départ : un site client, où un seul expert doit signer toutes les pages et tous les articles. Tout ce qui est nouveau est éteint par défaut : sans réglage, le graphe Schema est le même qu'en 0.9.0 (vérifié par comparaison automatique des deux versions).

Auteur unique (Réglages > SEO Bridge, ou API `/meta/settings` : `single_author`, `single_author_types`)
- Un compte WordPress choisi signe tous les contenus des types cochés (articles et pages par défaut), quel que soit l'utilisateur qui les crée ou les enregistre : éditeur, Enfold, API REST, modification rapide, importeur. Passe par le filtre `wp_insert_post_data`.
- Laissés tels quels : révisions, brouillons automatiques, corbeille, fichiers joints, types non cochés. Le filtre `gsb_single_author_apply` permet d'exclure un cas précis.
- Compte supprimé, retiré du site ou sans droit d'écriture (abonné) : refusé à l'enregistrement, et s'il le devient après coup WordPress reprend son comportement normal et l'écran le signale. Un compte supprimé remet le réglage à zéro.
- Seuls la clé de l'API ou un administrateur peuvent changer ce réglage.
- Attention : un compte de rôle Auteur qui enregistre un contenu le voit passer à l'auteur unique et ne peut plus le modifier ensuite. Les rôles Éditeur et Administrateur ne sont pas concernés.

Réattribution des contenus existants (bouton dans les réglages, ou `POST /author/reassign`)
- Sans `"confirm": true`, l'API donne seulement le nombre de contenus qui changeraient. Dans l'écran, une case de confirmation et une fenêtre de confirmation sont demandées.
- Seul l'auteur change, directement en base comme le fait WordPress quand on supprime un compte en réattribuant ses contenus : pas de révision, date de modification inchangée, données du constructeur Enfold non touchées.
- Contenus visés : publiés, programmés, brouillons, en attente et privés des types cochés.
- Journal des 5 dernières réattributions (`GET /author/journal`) avec l'ancien auteur de chaque contenu. Retour arrière par le bouton Annuler ou `POST /author/undo` (`{"run": "<identifiant>"}`) : chaque contenu retrouve son ancien auteur, sauf s'il a changé d'auteur depuis. Éteindre l'auteur unique avant un retour arrière, sinon il sera réimposé au prochain enregistrement.

Profil Person
- Nouveaux champs dans l'écran du compte : fonction, domaines d'expertise, image, profils publics, page de présentation. Aussi par l'API : `GET` et `POST /author/profile/<id>` (avec la biographie et le nom affiché).
- Le nœud Person garde son `@id` de la 0.9.0. Il reprend le nom affiché, la biographie, l'image, la fonction (`jobTitle`), les domaines (`knowsAbout`), les profils (`sameAs`). Un champ vide n'est jamais publié.
- Adresse (`url`) : la page de présentation si elle est publiée et indexable ; sinon la page auteur seulement si les pages auteurs sont indexables ; sinon aucune.
- Avec l'auteur unique : `worksFor` renvoie à l'Organization, un seul Person est publié sur les pages comme sur les articles, `Article.author` et `WebPage.author` renvoient à son `@id`, et la page de présentation devient une `ProfilePage`.

FAQ
- Mode autonome : la FAQ enregistrée par `/faq` devient un nœud `FAQPage` du graphe (`@id` adresse de la page suivie de `#faq`) au lieu d'un bloc séparé. Les questions et réponses sont publiées en texte brut : balises retirées, une espace entre deux paragraphes, entités décodées.
- Protection anti-doublon, dans tous les modes : si le texte du contenu porte déjà un FAQPage (script JSON-LD écrit à la main dans un bloc de code `av_codeblock`, microdonnées, accordéon Enfold avec son option de balisage FAQ) ou si un bloc FAQPage a été poussé par `/jsonld`, SEO Bridge n'émet pas le sien. Choix retenu : ne rien retirer du texte affiché, pour ne jamais modifier le rendu d'un contenu. Le contrôle JSON-LD signale ces contenus pour qu'ils soient nettoyés, et une fois le script retiré du texte, le FAQPage de SEO Bridge prend le relais tout seul.
- Le FAQPage ne sort qu'une fois par page, même si le thème appelle deux fois l'en-tête ou si Enfold passe deux fois par le texte. L'insertion automatique en fin de texte (`placement: "append"`) n'a lieu qu'une fois par page.
- `GET /faq/<id>` et `POST /faq` rendent aussi `check` : comparaison entre la FAQ enregistrée et les accordéons Enfold du texte (même nombre, mêmes questions et réponses), et la source d'un éventuel FAQPage concurrent.

Cohérence d'hôte
- Tous les `@id`, `url` et `item` du graphe qui désignent le site partent de `home_url` : une adresse du même site écrite avec ou sans www, ou en http, est ramenée à la forme du site. Les adresses externes et les fichiers des images ne sont pas touchés.

Contrôle des blocs JSON-LD tiers (bouton dans les réglages, ou `GET` et `POST /meta/jsonld-check`)
- Lit l'accueil (et une page du site au choix) comme un visiteur, puis le texte des contenus publiés. Signale, sans rien modifier : JSON invalide (avec une position approchée de l'erreur), Organization ou LocalBusiness en doublon de celui du graphe, FAQPage écrit à la main ou en double, adresse du site avec un autre hôte.
- Le dernier résultat est rendu dans `/meta/settings` sous `jsonld_check`.
- Les blocs de SEO Bridge portent maintenant une classe (`graphin-seo-graph` pour le graphe, `graphin-seo-block` pour les autres) qui permet de les reconnaître.

Sécurité
- Le graphe du mode autonome est encodé avec `JSON_HEX_TAG` : un titre, une biographie ou une fonction contenant `</script>` ne peut plus sortir du bloc JSON-LD. Cette faille existait en 0.9.0 pour la biographie de l'auteur et les titres.

Tests
- Banc de tests en ligne de commande dans `tests/` (doubles de WordPress, base SQLite en mémoire) : `php tests/run.php`, et `php tests/snapshot.php <dossier>` pour comparer le graphe de deux versions. Le dossier n'est pas inclus dans le zip.

## 0.9.0 (2026-11-23)

Graphe Schema du mode autonome complété sur les articles et les archives, comme le faisait Yoast. Cas de départ : un site client, où le passage de Yoast à SEO Bridge avait fait perdre Article, Person, CollectionPage et le fil d'Ariane des catégories.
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
- Reprise automatique des valeurs d'une 0.5.0 provisoire installée sur un site client (clés _graphin_seo_*).

## 0.5.0 (2026-10-22)

Nouveau module Meta : balise title, meta description, Open Graph et Twitter Card.
- Encadré « SEO Graph'in » dans l'éditeur de chaque contenu (titre, description, image de partage), avec compteurs et aperçu Google.
- Valeurs automatiques quand rien n'est saisi : titre du contenu, extrait ou début du texte, image à la une, image de partage par défaut (Réglages → SEO Bridge).
- API : /meta, /meta/<id>, /meta/bulk, /meta/default-image.
- Priorité sur Yoast SEO et Rank Math pour ces balises quand ils sont actifs.

## 0.4.0 (2026-07-09)

Version de référence importée dans GitHub depuis le dossier A WEB.
