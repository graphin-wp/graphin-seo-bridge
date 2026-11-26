# Graph'in SEO Bridge

Pont REST entre la plateforme SEO/GEO Graph'in et WordPress. Quatre métiers, zéro dépendance à Yoast, Rank Math ou WPCode :

1. **Meta** — balise `<title>`, meta description, Open Graph et Twitter Card. Saisie dans l'encadré « SEO Graph'in » de l'éditeur ou par l'API ; valeurs automatiques sinon (titre du contenu, extrait ou début du texte, image à la une, image de partage par défaut). Si Yoast SEO ou Rank Math est actif, SEO Bridge prend la priorité sur ces balises (le reste de ces extensions continue de fonctionner). Avec le **mode autonome** (éteint par défaut), SEO Bridge remplace entièrement Yoast ou Rank Math : canonical, robots, graphe Schema, sitemaps du core, import des valeurs de Yoast.
2. **Noindex** — balise meta robots (API `wp_robots` du core, WP 5.7+), en-tête HTTP `X-Robots-Tag` en renfort, exclusion automatique des sitemaps (core WordPress + Yoast si présent, via son filtre public, sans en dépendre).
3. **JSON-LD** — injection de blocs schema.org dans le `<head>`, en global (ex. `LocalBusiness` site-wide) ou scoped par page. Chaque bloc dans son propre `<script type="application/ld+json">`, jamais fusionnés.
4. **FAQ multi-builder** — une seule source de vérité (les Q/R poussées par l'agent) qui produit plusieurs rendus toujours synchrones avec le `FAQPage` JSON-LD injecté automatiquement dans le `<head>` : bloc Gutenberg natif (aperçu live), widget Elementor natif (`.elementor-accordion`), module Divi (`et_pb_accordion`), shortcode universel `[graphin_faq]`, et insertion automatique en fin de contenu (`placement: "append"`) pour un affichage sans intervention humaine.

5. **Auteur unique et profil Person** (depuis 0.10.0, éteint par défaut) : un compte choisi signe tous les contenus des types cochés, quel que soit l'utilisateur qui les crée ou les modifie. Les contenus existants se réattribuent en un clic, avec un journal et un retour arrière. Le profil du compte (fonction, domaines d'expertise, image, profils, page de présentation) alimente un nœud Person complet dans le graphe Schema.
6. **Contrôle JSON-LD** (depuis 0.10.0) : repère les blocs JSON-LD ajoutés hors de SEO Bridge qui sont invalides ou en doublon (Organization, LocalBusiness, FAQPage), sans les modifier.

## Fiche d'identité du site

Nom, description, organisation, logo, profils sociaux, raison sociale, SIRET, TVA, adresse, téléphone, e-mail et pages légales sont tenus par une bibliothèque commune aux extensions Graph'in, embarquée dans `includes/graphin-identity/` (voir son README). Écran : Réglages → Identité du site.

## Structure

```
graphin-seo-bridge/
├── graphin-seo-bridge.php            # Bootstrap : constantes + chargeur
├── admin/
│   └── class-gsb-admin.php           # Page Réglages → SEO Bridge (lecture seule)
├── assets/
│   └── js/
│       ├── faq-block.js              # Éditeur du bloc Gutenberg (vanilla JS, sans build)
│       └── meta-box.js               # Encadré « SEO Graph'in » : compteurs, aperçu Google, image
├── includes/
│   ├── class-gsb-helpers.php         # Auth, résolution id/url, validation, formatage
│   └── class-gsb-rest.php            # Routes REST + callbacks
├── modules/
│   ├── class-gsb-meta.php            # Titre, meta description, Open Graph, Twitter, encadré d'édition
│   ├── class-gsb-standalone.php      # Mode autonome : canonical, robots, graphe Schema, sitemaps, import Yoast
│   ├── class-gsb-author.php          # Auteur unique, réattribution, profil Person
│   ├── class-gsb-check.php           # Contrôle des blocs JSON-LD tiers
│   ├── class-gsb-noindex.php         # wp_robots, X-Robots-Tag, sitemaps
│   ├── class-gsb-jsonld.php          # Impression wp_head + stockage des blocs
│   ├── class-gsb-faq.php             # Stockage, shortcode, bloc Gutenberg, auto-append
│   └── class-gsb-faq-elementor.php   # Widget Elementor natif (chargé si Elementor actif)
├── tests/                            # Banc de tests CLI (hors zip) : php tests/run.php
└── README.md
```

## Installation

1. Déposer le dossier `graphin-seo-bridge/` dans `wp-content/plugins/`.
2. Activer le plugin, puis aller dans **Réglages → SEO Bridge** et cliquer sur **Générer une clé** (ou coller une clé existante). Elle est stockée chiffrée (AES-256-GCM, clé dérivée des salts WordPress).
3. Copier la clé affichée (une seule fois) et la coller dans la plateforme Graph'in.

Alternative pour les puristes : définir `GRAPHIN_SEO_BRIDGE_KEY` dans `wp-config.php` — la constante reste prioritaire et désactive la gestion via l'interface.

## Authentification

Toutes les routes acceptent :
- le header `X-Graphin-Key: <clé>` (comparaison à temps constant), **ou**
- un utilisateur WordPress avec la capacité `edit_others_posts` (Application Passwords).

## Endpoints REST — `wp-json/graphin-seo/v1`

### Meta

| Route | Méthode | Corps / retour |
|---|---|---|
| `/meta/<id>` | GET | Valeurs saisies (`saved`) et valeurs réellement imprimées (`rendered`) |
| `/meta` | POST | `{ "id": 123 \| "url": "…", "title": "…", "description": "…", "image_id": 456 \| "image_url": "…" }` — chaque champ est facultatif, une valeur vide l'efface |
| `/meta/bulk` | POST | `{ "items": [ { "id": 123, "title": "…", "description": "…" } ] }` — max 200/appel |
| `/meta/default-image` | GET · POST | `{ "image_id": 456 \| "image_url": "…" }` — image de partage par défaut du site |
| `/meta/settings` | GET · POST | Mode autonome : `enabled`, `separator`, `site_name`, `site_description`, `org_name`, `org_logo`, `same_as`, `facebook`, `author_noindex`, `attachment_redirect` |
| `/meta/import-yoast` | POST | Reprend les réglages et les valeurs de chaque page depuis Yoast (Yoast doit être actif) |
| `/meta/settings` (suite) | GET · POST | Auteur unique : `single_author` (identifiant du compte, 0 = éteint), `single_author_types` (ex. `["post","page"]`). En lecture : `single_author_active`, `single_author_name`, `single_author_issue`, et `jsonld_check` (dernier contrôle). Écriture réservée à la clé ou à un administrateur |
| `/meta/jsonld-check` | GET · POST | Dernier contrôle des blocs JSON-LD tiers, ou nouveau contrôle (`{ "url": "…" }` facultatif, page du site à lire en plus de l'accueil) |

### Auteur unique et profil Person

Réservé à la clé ou à un administrateur, sauf le profil (clé ou droit de modifier ce compte).

| Route | Méthode | Corps / retour |
|---|---|---|
| `/author/reassign` | POST | `{ "confirm": true }` réattribue les contenus existants des types cochés à l'auteur unique. Sans `confirm`, rend seulement le nombre de contenus concernés |
| `/author/journal` | GET | Dernières réattributions (5 au plus) : identifiant, date, nombre de contenus, état |
| `/author/undo` | POST | `{ "run": "<identifiant>" }` rend à chaque contenu son ancien auteur (sauf s'il a changé depuis) |
| `/author/profile/<id>` | GET · POST | `job_title`, `knows_about` (liste), `image` (identifiant de médiathèque ou adresse), `same_as` (liste d'adresses), `about_page` (identifiant de page), `description` (biographie), `display_name`. Rend aussi le nœud Person tel qu'il sera publié |

Activer sur un site : 1. créer ou choisir le compte et remplir son profil (biographie, fonction, domaines, page de présentation), 2. choisir ce compte comme auteur unique, 3. réattribuer les contenus existants, 4. vérifier le graphe d'une page et d'un article.

Titre limité à 200 caractères, description à 320 (viser 50-60 et 140-155).

Remplacer Yoast sur un site : 1. Importer depuis Yoast, 2. Activer le mode autonome, 3. comparer les pages, 4. désactiver puis supprimer Yoast.

### Noindex

| Route | Méthode | Corps / retour |
|---|---|---|
| `/robots/<id>` | GET | État d'un contenu |
| `/robots` | GET | Liste des contenus noindexés |
| `/robots` | POST | `{ "id": 123 \| "url": "…", "noindex": true }` |
| `/robots/bulk` | POST | `{ "ids": [1,2,3], "noindex": true }` — max 200/appel |

### JSON-LD

| Route | Méthode | Corps / retour |
|---|---|---|
| `/jsonld/global` | GET | Blocs site-wide |
| `/jsonld/global` | POST | `{ "blocks": [ { "@context": "https://schema.org", "@type": "LocalBusiness", … } ] }` — `blocks: []` supprime tout |
| `/jsonld/<id>` | GET | Blocs d'une page |
| `/jsonld` | POST | `{ "id": 123 \| "url": "…", "blocks": [ … ] }` |

Chaque bloc doit contenir `@context` et `@type`. Maximum 10 blocs par scope.

### FAQ

| Route | Méthode | Corps / retour |
|---|---|---|
| `/faq/<id>` | GET | Items + `placement` actif + aperçu du JSON-LD généré + `check` (comparaison avec les accordéons Enfold du texte, FAQPage concurrent éventuel) |
| `/faq` | POST | `{ "id": 123 \| "url": "…", "items": [ { "q": "…", "a": "…" } ], "placement": "manual" \| "append" }` — `items: []` supprime tout, max 50 questions. `placement` optionnel, défaut `"manual"` |

## Exemples

Noindexer une page :
```bash
curl -X POST https://www.site-client.fr/wp-json/graphin-seo/v1/robots \
  -H "X-Graphin-Key: $CLE" -H "Content-Type: application/json" \
  -d '{"url":"https://www.site-client.fr/crea/exemple/","noindex":true}'
```

Pousser un LocalBusiness site-wide :
```bash
curl -X POST https://www.site-client.fr/wp-json/graphin-seo/v1/jsonld/global \
  -H "X-Graphin-Key: $CLE" -H "Content-Type: application/json" \
  -d '{"blocks":[{"@context":"https://schema.org","@type":"LocalBusiness","name":"Exemple","address":{"@type":"PostalAddress","addressLocality":"Nantes"}}]}'
```

Pousser la FAQ d'une page :
```bash
curl -X POST https://www.site-client.fr/wp-json/graphin-seo/v1/faq \
  -H "X-Graphin-Key: $CLE" -H "Content-Type: application/json" \
  -d '{"url":"https://www.site-client.fr/services/naming/","items":[{"q":"Qu’est-ce que le naming ?","a":"Le naming est la création du nom d’une marque…"}]}'
```

## Intégrations FAQ

Une seule donnée poussée par l'API (`/faq`), plusieurs façons de l'afficher. Le client garde sa FAQ même en changeant de méthode d'affichage — seule la présentation change, jamais la donnée.

### Bloc Gutenberg

« FAQ Graph'in » dans l'inserteur de blocs natif. Rendu dynamique (`render_callback` PHP, rien n'est sauvegardé dans `post_content`), aperçu live dans l'éditeur via `wp.serverSideRender`. Réglage : ID du contenu (0 = contenu courant) en barre latérale. Aucun outil de build requis — script éditeur en JS vanilla (`assets/js/faq-block.js`).

### Widget Elementor

« FAQ Graph'in » dans le panneau Elementor (catégorie Général), enregistré uniquement si Elementor est actif (`modules/class-gsb-faq-elementor.php`, chargé à la volée). Markup avec les classes `.elementor-accordion-item` / `.elementor-tab-title` / `.elementor-tab-content` pour hériter du style natif Elementor. ⚠️ Handles d'assets (`accordion` / `widget-accordion`) et markup alignés sur le widget Accordion natif d'Elementor — non testés en conditions réelles dans ce dépôt (Elementor absent), à valider visuellement sur le premier site client équipé.

### Module Divi

`[graphin_faq style='divi']` — génère un `et_pb_accordion` / `et_pb_toggle` natif (même principe que la variante Enfold ci-dessous).

### Shortcode universel `[graphin_faq]`

À placer **une fois** dans la page (onglet Texte, puis bascule ALB si Enfold). Les mises à jour de contenu passent ensuite uniquement par l'API — accordéon et JSON-LD restent synchrones.

- `[graphin_faq]` — rendu autonome `<details>/<summary>` : zéro JS, accessible, stylable par client via les variables CSS `--graphin-faq-accent` (défaut : teal Graph'in `#00a199`) et `--graphin-faq-border`.
- `[graphin_faq style='enfold']` — sort de vrais shortcodes `av_toggle_container` (accordéon Enfold natif) avec `faq_markup=''` : le schema `FAQPage` vient exclusivement du Bridge, jamais doublé. Les apostrophes droites sont converties en typographiques dans les attributs `title` (règle anti-casse Enfold). ⚠️ Si l'option Enfold « load assets only when needed » est active, les assets toggle peuvent manquer (shortcode généré dynamiquement, absent de `post_content`) — préférer alors le rendu autonome.
- `[graphin_faq style='divi']` — accordéon Divi natif (`et_pb_accordion`).
- `[graphin_faq id='123']` — afficher la FAQ d'un autre contenu.

### Insertion automatique (`placement: "append"`)

Si l'agent pousse la FAQ avec `"placement": "append"` sur `POST /faq`, elle est ajoutée en fin de contenu via le filtre `the_content` — aucune intervention humaine sur la page. Garde-fous : boucle principale uniquement (`is_main_query()` + `in_the_loop()`), et pas de doublon si le shortcode `[graphin_faq]` est déjà présent manuellement dans le contenu. `placement: "manual"` (défaut) laisse le client choisir bloc / widget / module / shortcode.

## Décisions de conception

- **Une donnée, N rendus.** L'agent pousse la liste des Q/R ; l'accordéon (quel que soit le builder) et le `FAQPage` JSON-LD en sont dérivés. Ils ne peuvent pas diverger.
- **Sécurité d'impression.** `wp_json_encode` échappe les slashes : `</script>` devient `<\/script>`, aucune injection possible dans le `<head>`.
- **Un seul FAQPage par page.** En mode autonome, la FAQ est un nœud du graphe. Si le texte d'un contenu porte déjà un FAQPage (script écrit à la main, microdonnées, option de balisage FAQ d'un accordéon Enfold) ou si un FAQPage a été poussé par `/jsonld`, SEO Bridge n'émet pas le sien et ne retire rien du texte : le contrôle JSON-LD signale le contenu à nettoyer.
- **Désinstallation non destructive.** Les metas (`_graphin_noindex`, `_graphin_jsonld`, `_graphin_faq`) et l'option globale sont conservées : on ne ré-indexe jamais 175 pages ni ne supprime un balisage par accident en supprimant un plugin.
- **Clé gérée dans l'admin, stockée chiffrée.** AES-256-GCM avec clé dérivée des salts WordPress (pattern Agent-Ready) : un export SQL ne suffit pas à la lire. Affichée en clair une seule fois, à la génération. La constante `GRAPHIN_SEO_BRIDGE_KEY` (wp-config.php) reste supportée et prioritaire.
