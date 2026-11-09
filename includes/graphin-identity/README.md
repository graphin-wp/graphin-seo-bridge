# Fiche d'identité du site (bibliothèque commune Graph'in)

Dossier copié **à l'identique** dans Graph'in Cookies, Graph'in SEO Bridge et Graph'in Agent-Ready (`includes/graphin-identity/`). Quand plusieurs de ces extensions sont actives, seule la copie la plus récente est chargée (numéro dans `load.php`). Aucune extension ne dépend d'une autre.

## Modifier la bibliothèque

1. Modifier les fichiers dans une des extensions.
2. Monter le numéro dans `load.php` (`$GLOBALS['graphin_identity_copies'][ __DIR__ ] = 'x.y.z';`).
3. Recopier le dossier entier dans les deux autres extensions.

Ne jamais changer la forme de `load.php` : une ancienne copie et une nouvelle doivent pouvoir cohabiter.

## Brancher une extension

```php
require_once __DIR__ . '/includes/graphin-identity/load.php';
graphin_identity_use( 'seo-bridge' ); // 'cookies', 'seo-bridge' ou 'agent-ready'
add_filter( 'graphin_identity_legacy_seo-bridge', array( 'GSB_Standalone', 'legacy_identity' ) );
```

Le filtre `graphin_identity_legacy_{nom}` rend les anciens réglages de l'extension (champ de la fiche => valeur). Ils sont repris une seule fois, en saisie manuelle, sans écraser une saisie existante. Chaque extension garde ainsi la connaissance de ses propres options.

## Lire la fiche (après `plugins_loaded`)

```php
graphin_identity();                 // tableau complet
graphin_identity_get( 'phone' );    // une valeur
graphin_identity_source( 'phone' ); // « Saisie », « Yoast », « Mentions légales »…
Graphin_Identity::page_url( 'legal_page' );
Graphin_Identity::logo_image();        // array( url, largeur, hauteur )
Graphin_Identity::postal_address();    // PostalAddress schema.org
Graphin_Identity::schema_properties(); // legalName, vatID, identifier, address, telephone, email
Graphin_Identity::set_manual( array( 'phone' => '02 40 12 34 56' ) ); // '' rend la main à l'automatique
Graphin_Identity::fill_manual( array( 'phone' => '…' ) ); // seulement si le champ n'a pas de saisie
```

La fiche calculée est gardée dans l'option `graphin_identity_cache` (une lecture par visite). Elle est recalculée quand une saisie ou une fouille change, quand un réglage lu change (nom, slogan, logo, Yoast, Rank Math, Enfold, extensions actives), quand une page change de statut, et au plus tard chaque jour.

Filtre `graphin_identity` sur le tableau final ; filtre `graphin_identity_agencies` pour la liste des agences dont les crédits sont écartés de la fouille.

## Champs

`name`, `description`, `org_name`, `legal_name`, `siret`, `vat`, `street`, `postal_code`, `city`, `country`, `phone`, `email`, `logo`, `same_as`, `facebook`, `legal_page`, `privacy_page`, `contact_page`.

## Ordre de confiance

1. Saisie manuelle (Réglages > Identité du site)
2. Yoast SEO ou Rank Math, lus à la volée (même désactivés, leurs réglages restent en base)
3. WordPress et le thème : nom, slogan (sauf celui posé par défaut), logo du thème ou d'Enfold, icône du site, page de confidentialité, icônes sociales d'Enfold
4. Fouille : pages mentions légales, contact et confidentialité repérées par leur titre ; texte de ces pages et pied de page de l'accueil. Blocs hébergeur, conception et crédits écartés.

Les profils sociaux (`same_as`) se cumulent entre les sources 2 à 4 ; une saisie manuelle les remplace tous.

La fouille tourne par le cron de WordPress à la première installation et quand une page repérée est enregistrée, ou à la demande (bouton « Fouiller le site maintenant »). Jamais pendant une visite.
