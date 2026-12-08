<?php
session_start();
require_once __DIR__ . '/connexion.php';

function h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function dateFr($date): string
{
    return date('d/m/Y à H:i', strtotime($date));
}

function statutBillet(array $billet): string
{
    if ($billet['statut'] === 'annule') {
        return 'annule';
    }

    if ($billet['statut'] === 'utilise') {
        return 'utilise';
    }

    if (strtotime($billet['expiration']) <= time()) {
        return 'expire';
    }

    return 'valide';
}

function libelleStatut(string $statut): string
{
    $libelles = [
        'valide' => 'VALIDE',
        'utilise' => 'UTILISÉ',
        'expire' => 'EXPIRÉ',
        'annule' => 'ANNULÉ'
    ];

    return $libelles[$statut] ?? 'INCONNU';
}

function lireBillet(PDO $pdo, string $sql, array $params): ?array
{
    $requete = $pdo->prepare($sql);
    $requete->execute($params);
    $resultat = $requete->fetch();

    return $resultat ?: null;
}

function chargerHistorique(PDO $pdo, int $billetId): array
{
    $requete = $pdo->prepare(
        "SELECT ancien_statut, nouveau_statut, commentaire, date_action
         FROM historique_billets
         WHERE billet_id = :id
         ORDER BY date_action DESC"
    );

    $requete->execute(['id' => $billetId]);

    return $requete->fetchAll();
}

$sqlBillet = "
    SELECT
        b.id AS billet_id,
        b.numero_billet,
        b.jeton_qr,
        b.statut,
        b.expiration,
        b.date_utilisation,
        b.date_creation AS date_creation_billet,
        r.id AS reservation_id,
        r.reference,
        r.nom,
        r.prenom,
        r.telephone,
        r.email,
        r.depart,
        r.destination,
        r.date_depart,
        r.categorie_passager,
        r.nombre_places,
        r.prix_unitaire,
        r.montant_total,
        r.mode_paiement,
        r.statut_paiement,
        r.date_creation AS date_creation_reservation
    FROM billets b
    INNER JOIN reservations r ON r.id = b.reservation_id
";

$tarifs = [
    'adulte' => 15000,
    'enfant' => 7500,
    'resident' => 12000,
    'goreen' => 5000
];

$categories = [
    'adulte' => 'Adulte',
    'enfant' => 'Enfant',
    'resident' => 'Résident',
    'goreen' => 'Goréen'
];

$modesPaiement = [
    'wave' => 'Wave',
    'orange_money' => 'Orange Money',
    'carte_bancaire' => 'Carte bancaire',
    'especes' => 'Espèces'
];

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$csrf = $_SESSION['csrf'];
$erreur = '';
$message = '';
$billet = null;
$historique = [];

// Traitement des formulaires
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $jetonEnvoye = $_POST['csrf'] ?? '';

    if (
        !is_string($jetonEnvoye) ||
        !hash_equals($_SESSION['csrf'], $jetonEnvoye)
    ) {
        $erreur = 'Formulaire expiré. Recharge la page puis réessaie.';
    } else {
        $action = $_POST['action'] ?? '';

        // NOUVELLE RÉSERVATION
        if ($action === 'reserver') {
            $nom = trim($_POST['nom'] ?? '');
            $prenom = trim($_POST['prenom'] ?? '');
            $telephone = trim($_POST['telephone'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $dateDepart = trim($_POST['date_depart'] ?? '');
            $categorie = $_POST['categorie_passager'] ?? '';
            $nombrePlaces = filter_var(
                $_POST['nombre_places'] ?? null,
                FILTER_VALIDATE_INT
            );
            $modePaiement = $_POST['mode_paiement'] ?? '';

            $dateObjet = DateTimeImmutable::createFromFormat(
                '!Y-m-d\TH:i',
                $dateDepart
            );

            $dateValide = $dateObjet !== false
                && $dateObjet->format('Y-m-d\TH:i') === $dateDepart;

            if (
                $nom === '' || $prenom === '' || $telephone === '' ||
                mb_strlen($nom) > 100 ||
                mb_strlen($prenom) > 100 ||
                mb_strlen($telephone) > 30
            ) {
                $erreur = 'Renseigne correctement ton nom, prénom et téléphone.';
            } elseif (
                $email !== '' &&
                (!filter_var($email, FILTER_VALIDATE_EMAIL) ||
                 mb_strlen($email) > 190)
            ) {
                $erreur = 'Adresse e-mail invalide.';
            } elseif (
                !$dateValide || $dateObjet->getTimestamp() <= time()
            ) {
                $erreur = 'Choisis une date de départ future valide.';
            } elseif (!isset($tarifs[$categorie])) {
                $erreur = 'Catégorie de passager invalide.';
            } elseif (
                $nombrePlaces === false ||
                $nombrePlaces < 1 ||
                $nombrePlaces > 10
            ) {
                $erreur = 'Le nombre de places doit être compris entre 1 et 10.';
            } elseif (!isset($modesPaiement[$modePaiement])) {
                $erreur = 'Choisis un mode de paiement valide.';
            } else {
                $prixUnitaire = $tarifs[$categorie];
                $montantTotal = $prixUnitaire * $nombrePlaces;

                $dateDepartSql = $dateObjet->format('Y-m-d H:i:s');
                $expiration = $dateObjet
                    ->modify('+24 hours')
                    ->format('Y-m-d H:i:s');

                $reference = 'SV-' . date('Ymd') . '-' .
                    strtoupper(bin2hex(random_bytes(6)));

                $numeroBillet = 'BIL-' .
                    strtoupper(bin2hex(random_bytes(5)));

                $jetonQr = bin2hex(random_bytes(32));

                try {
                    $pdo->beginTransaction();

                    $requete = $pdo->prepare(
                        "INSERT INTO reservations (
                            reference, nom, prenom, telephone, email,
                            depart, destination, date_depart,
                            categorie_passager, nombre_places,
                            prix_unitaire, montant_total,
                            mode_paiement, statut_paiement
                        ) VALUES (
                            :reference, :nom, :prenom, :telephone, :email,
                            'Dakar', 'Ziguinchor', :date_depart,
                            :categorie, :nombre_places,
                            :prix, :total, :mode, 'simule'
                        )"
                    );

                    $requete->execute([
                        'reference' => $reference,
                        'nom' => $nom,
                        'prenom' => $prenom,
                        'telephone' => $telephone,
                        'email' => $email !== '' ? $email : null,
                        'date_depart' => $dateDepartSql,
                        'categorie' => $categorie,
                        'nombre_places' => $nombrePlaces,
                        'prix' => $prixUnitaire,
                        'total' => $montantTotal,
                        'mode' => $modePaiement
                    ]);

                    $reservationId = (int)$pdo->lastInsertId();

                    $requete = $pdo->prepare(
                        "INSERT INTO billets (
                            reservation_id, numero_billet,
                            jeton_qr, statut, expiration
                        ) VALUES (
                            :reservation_id, :numero,
                            :jeton, 'valide', :expiration
                        )"
                    );

                    $requete->execute([
                        'reservation_id' => $reservationId,
                        'numero' => $numeroBillet,
                        'jeton' => $jetonQr,
                        'expiration' => $expiration
                    ]);

                    $billetId = (int)$pdo->lastInsertId();

                    $requete = $pdo->prepare(
                        "INSERT INTO historique_billets (
                            billet_id, ancien_statut,
                            nouveau_statut, commentaire
                        ) VALUES (
                            :billet_id, NULL, 'valide',
                            'Création du billet - paiement simulé'
                        )"
                    );

                    $requete->execute(['billet_id' => $billetId]);

                    $pdo->commit();

                    header(
                        'Location: index.php?billet=' .
                        rawurlencode($reference)
                    );
                    exit;

                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }

                    error_log($e->getMessage());
                    $erreur = 'Impossible de créer le billet. Vérifie la base de données puis réessaie.';
                }
            }
        }

        // RECHERCHE D'UN BILLET
        elseif ($action === 'rechercher') {
            $telephoneRecherche = trim(
                $_POST['telephone_recherche'] ?? ''
            );
            $referenceRecherche = strtoupper(trim(
                $_POST['reference_recherche'] ?? ''
            ));

            if ($telephoneRecherche === '' || $referenceRecherche === '') {
                $erreur = 'Saisis ton téléphone et ta référence de réservation.';
            } elseif (
                mb_strlen($telephoneRecherche) > 30 ||
                mb_strlen($referenceRecherche) > 40
            ) {
                $erreur = 'Les informations saisies sont trop longues.';
            } else {
                header(
                    'Location: index.php?telephone=' .
                    rawurlencode($telephoneRecherche) .
                    '&reference=' .
                    rawurlencode($referenceRecherche)
                );
                exit;
            }
        }
    }
}

// Affichage du billet après création ou recherche
$referenceAffichee = trim($_GET['billet'] ?? '');
$telephoneRecherche = trim($_GET['telephone'] ?? '');

if ($referenceAffichee === '') {
    $referenceAffichee = strtoupper(trim($_GET['reference'] ?? ''));
}

if ($referenceAffichee !== '' && $telephoneRecherche !== '') {
    $billet = lireBillet(
        $pdo,
        $sqlBillet . "
         WHERE r.reference = :reference
           AND r.telephone = :telephone
         LIMIT 1",
        [
            'reference' => $referenceAffichee,
            'telephone' => $telephoneRecherche
        ]
    );

    if (!$billet) {
        $message = 'Aucun billet trouvé avec ce téléphone et cette référence.';
    }
} elseif ($referenceAffichee !== '') {
    // Après une réservation, la référence aléatoire permet de retrouver
    // le billet créé dans cette démonstration.
    $billet = lireBillet(
        $pdo,
        $sqlBillet . "
         WHERE r.reference = :reference
         LIMIT 1",
        ['reference' => $referenceAffichee]
    );
}

if ($billet) {
    $historique = chargerHistorique($pdo, (int)$billet['billet_id']);
    $statutActuel = statutBillet($billet);
} else {
    $statutActuel = null;
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SamaVoyage - Dakar à Ziguinchor</title>
    <link rel="stylesheet" href="/samavoyage1/css/style.css?v=3">
</head>
<body>

<header class="entete">
    <div class="entete-contenu">
        <div class="logo">
            <div class="logo-icone">⚓</div>
            <div>
                <h1>SamaVoyage</h1>
                <p>Votre traversée en toute simplicité</p>
            </div>
        </div>
        <div class="badge-securite">✓ Réservation en ligne</div>
    </div>
</header>

<main class="conteneur">
    <section class="introduction">
        <span class="surtitre">Voyage maritime</span>
        <h2>Réservez votre traversée</h2>
        <p>
            Préparez votre voyage entre Dakar et Ziguinchor,
            puis retrouvez votre billet et ses informations au même endroit.
        </p>
    </section>

    <?php if ($erreur !== ''): ?>
        <div class="message message-erreur"><?= h($erreur) ?></div>
    <?php endif; ?>

    <?php if ($message !== ''): ?>
        <div class="message message-erreur"><?= h($message) ?></div>
    <?php endif; ?>

    <div class="grille">

        <!-- FORMULAIRE DE RÉSERVATION -->
        <section class="carte formulaire-reservation">
            <div class="carte-titre">
                <div class="carte-icone">📝</div>
                <div>
                    <h3>Votre réservation</h3>
                    <p>Renseignez les informations du voyageur.</p>
                </div>
            </div>

            <div class="etapes">
                <div class="etape">1. Réservation</div>
                <div class="etape">2. Paiement simulé</div>
                <div class="etape">3. Billet</div>
            </div>

            <div class="trajet">
                <div>
                    <div class="ville-petit">Départ</div>
                    <div class="ville-nom">Dakar</div>
                </div>
                <div class="fleche-trajet">➜</div>
                <div>
                    <div class="ville-petit">Destination</div>
                    <div class="ville-nom">Ziguinchor</div>
                </div>
            </div>

            <form method="post" action="index.php">
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                <input type="hidden" name="action" value="reserver">

                <div class="ligne-formulaire">
                    <div class="groupe">
                        <label for="nom">Nom *</label>
                        <input type="text" id="nom" name="nom"
                               maxlength="100" autocomplete="family-name"
                               placeholder="Votre nom" required>
                    </div>
                    <div class="groupe">
                        <label for="prenom">Prénom *</label>
                        <input type="text" id="prenom" name="prenom"
                               maxlength="100" autocomplete="given-name"
                               placeholder="Votre prénom" required>
                    </div>
                </div>

                <div class="groupe">
                    <label for="telephone">Téléphone *</label>
                    <input type="tel" id="telephone" name="telephone"
                           maxlength="30" autocomplete="tel"
                           placeholder="Ex. : 77 000 00 00" required>
                </div>

                <div class="groupe">
                    <label for="email">Adresse e-mail (facultatif)</label>
                    <input type="email" id="email" name="email"
                           maxlength="190" autocomplete="email"
                           placeholder="exemple@email.com">
                </div>

                <div class="groupe">
                    <label for="date_depart">Date et heure de départ *</label>
                    <input type="datetime-local" id="date_depart"
                           name="date_depart"
                           min="<?= h(date('Y-m-d\TH:i', time() + 60)) ?>"
                           required>
                </div>

                <div class="groupe">
                    <label for="categorie_passager">Catégorie de passager *</label>
                    <select id="categorie_passager"
                            name="categorie_passager" required>
                        <?php foreach ($categories as $cle => $libelle): ?>
                            <option value="<?= h($cle) ?>">
                                <?= h($libelle) ?> —
                                <?= number_format($tarifs[$cle], 0, ',', ' ') ?> FCFA
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <p class="texte-aide">
                        Tarifs de démonstration à confirmer avant utilisation réelle.
                    </p>
                </div>

                <div class="groupe">
                    <label for="nombre_places">Nombre de places *</label>
                    <select id="nombre_places" name="nombre_places" required>
                        <?php for ($i = 1; $i <= 10; $i++): ?>
                            <option value="<?= $i ?>">
                                <?= $i ?> place<?= $i > 1 ? 's' : '' ?>
                            </option>
                        <?php endfor; ?>
                    </select>
                </div>

                <div class="groupe">
                    <label>Mode de paiement *</label>

                    <?php
                    $imagesPaiement = [
                        'wave' => 'wave.jpg',
                        'orange_money' => 'orange-money.jpg',
                        'carte_bancaire' => 'carte-bancaire.jpg',
                        'especes' => 'especes.jpg'
                    ];
                    ?>

                    <div class="modes-paiement">
                        <?php foreach ($modesPaiement as $cle => $libelle): ?>
                            <label class="mode-paiement">
                                <input type="radio"
                                       name="mode_paiement"
                                       value="<?= h($cle) ?>"
                                       required
                                       <?= $cle === 'wave' ? 'checked' : '' ?>>

                                <img
                                    src="images/<?= h($imagesPaiement[$cle]) ?>"
                                    alt="<?= h($libelle) ?>"
                                    class="image-paiement"
                                    loading="lazy"
                                >

                                <span><?= h($libelle) ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>

                    <p class="texte-aide">
                        Paiement simulé : aucun argent ne sera débité.
                    </p>
                </div>

                <div class="resume-total">
                    <span>Montant total estimé</span>
                    <strong id="montant-total">
                        <?= number_format($tarifs['adulte'], 0, ',', ' ') ?> FCFA
                    </strong>
                </div>

                <button type="submit" class="bouton">
                    Confirmer la réservation →
                </button>
            </form>
        </section>

        <!-- BILLET ET HISTORIQUE -->
        <section class="carte carte-billet">
            <div class="carte-titre">
                <div class="carte-icone">🎫</div>
                <div>
                    <h3>Votre billet</h3>
                    <p>Le billet et son statut apparaîtront ici.</p>
                </div>
            </div>

            <?php if ($billet): ?>
                <article class="billet">
                    <div class="billet-entete">
                        <div class="billet-marque">
                            <div>
                                <h3>SamaVoyage</h3>
                                <p>Billet de traversée maritime</p>
                            </div>
                            <span class="statut statut-<?= h($statutActuel) ?>">
                                <?= h(libelleStatut($statutActuel)) ?>
                            </span>
                        </div>
                    </div>

                    <div class="billet-trajet">
                        <div>
                            <div class="ville-petit">Départ</div>
                            <div class="billet-ville"><?= h($billet['depart']) ?></div>
                        </div>
                        <div class="fleche-trajet">➜</div>
                        <div>
                            <div class="ville-petit">Destination</div>
                            <div class="billet-ville"><?= h($billet['destination']) ?></div>
                        </div>
                    </div>

                    <div class="billet-corps">
                        <div class="reference-billet">
                            <span>Référence de réservation</span>
                            <strong><?= h($billet['reference']) ?></strong>
                        </div>

                        <div class="details-billet">
                            <div class="detail">
                                <span class="libelle">Numéro du billet</span>
                                <span class="valeur"><?= h($billet['numero_billet']) ?></span>
                            </div>
                            <div class="detail">
                                <span class="libelle">Passager</span>
                                <span class="valeur">
                                    <?= h($billet['prenom'] . ' ' . $billet['nom']) ?>
                                </span>
                            </div>
                            <div class="detail">
                                <span class="libelle">Téléphone</span>
                                <span class="valeur"><?= h($billet['telephone']) ?></span>
                            </div>
                            <div class="detail">
                                <span class="libelle">E-mail</span>
                                <span class="valeur"><?= h($billet['email'] ?: 'Non renseigné') ?></span>
                            </div>
                            <div class="detail">
                                <span class="libelle">Date de départ</span>
                                <span class="valeur"><?= h(dateFr($billet['date_depart'])) ?></span>
                            </div>
                            <div class="detail">
                                <span class="libelle">Catégorie</span>
                                <span class="valeur">
                                    <?= h($categories[$billet['categorie_passager']] ?? $billet['categorie_passager']) ?>
                                </span>
                            </div>
                            <div class="detail">
                                <span class="libelle">Nombre de places</span>
                                <span class="valeur"><?= (int)$billet['nombre_places'] ?></span>
                            </div>
                            <div class="detail">
                                <span class="libelle">Prix par place</span>
                                <span class="valeur">
                                    <?= number_format((float)$billet['prix_unitaire'], 0, ',', ' ') ?> FCFA
                                </span>
                            </div>
                            <div class="detail">
                                <span class="libelle">Montant total</span>
                                <span class="valeur">
                                    <?= number_format((float)$billet['montant_total'], 0, ',', ' ') ?> FCFA
                                </span>
                            </div>
                            <div class="detail">
                                <span class="libelle">Mode de paiement</span>
                                <span class="valeur">
                                    <?= h($modesPaiement[$billet['mode_paiement']] ?? $billet['mode_paiement']) ?>
                                </span>
                            </div>
                            <div class="detail">
                                <span class="libelle">Statut du paiement</span>
                                <span class="valeur">SIMULÉ</span>
                            </div>
                            <div class="detail">
                                <span class="libelle">Réservation créée</span>
                                <span class="valeur">
                                    <?= h(dateFr($billet['date_creation_reservation'])) ?>
                                </span>
                            </div>
                        </div>

                        <div class="qr-section">
                            <strong>QR code du billet</strong>
                            <img
                                src="https://api.qrserver.com/v1/create-qr-code/?size=180x180&amp;data=<?= rawurlencode($billet['jeton_qr']) ?>"
                                alt="QR code du billet"
                                width="180"
                                height="180"
                            >
                            <p>Identifiant sécurisé associé à ce billet.</p>
                        </div>

                        <div class="expiration">
                            <strong>Expiration :</strong><br>
                            <?= h(dateFr($billet['expiration'])) ?><br>
                            <small>
                                Le billet expire 24 heures après le départ prévu,
                                sauf s'il est utilisé ou annulé.
                            </small>
                        </div>

                        <?php if (!empty($billet['date_utilisation'])): ?>
                            <div class="expiration">
                                <strong>Date d'utilisation :</strong><br>
                                <?= h(dateFr($billet['date_utilisation'])) ?>
                            </div>
                        <?php endif; ?>

                        <p class="texte-aide">
                            Le paiement est simulé : ce billet ne constitue pas
                            une preuve de paiement réel.
                        </p>
                    </div>
                </article>

                <div class="boutons-actions no-print">
                    <button type="button" class="bouton" onclick="window.print()">
                        Imprimer / Enregistrer en PDF
                    </button>
                </div>

                <section class="historique">
                    <div class="historique-entete">
                        <h3>Historique du billet</h3>
                        <p>Les événements enregistrés pour ce billet.</p>
                    </div>

                    <div class="table-conteneur">
                        <table>
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th>Ancien statut</th>
                                    <th>Nouveau statut</th>
                                    <th>Détail</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!$historique): ?>
                                    <tr>
                                        <td colspan="4" class="table-vide">
                                            Aucun événement enregistré.
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($historique as $ligne): ?>
                                        <tr>
                                            <td><?= h(dateFr($ligne['date_action'])) ?></td>
                                            <td><?= h($ligne['ancien_statut'] ?? '—') ?></td>
                                            <td><?= h($ligne['nouveau_statut']) ?></td>
                                            <td><?= h($ligne['commentaire'] ?? '') ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </section>
            <?php else: ?>
                <div class="billet-vide">
                    <div class="illustration">🎫</div>
                    <h4>Aucun billet affiché</h4>
                    <p>
                        Effectue une réservation ou recherche un billet
                        avec ton téléphone et ta référence.
                    </p>
                </div>
            <?php endif; ?>

            <!-- RECHERCHE DE BILLET -->
            <section class="historique">
                <div class="historique-entete">
                    <h3>Retrouver mes billets</h3>
                    <p>Saisis les informations de ta réservation.</p>
                </div>

                <form method="post" action="index.php">
                    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                    <input type="hidden" name="action" value="rechercher">

                    <div class="groupe">
                        <label for="telephone_recherche">
                            Téléphone de réservation
                        </label>
                        <input type="tel" id="telephone_recherche"
                               name="telephone_recherche" maxlength="30"
                               placeholder="Ton numéro de téléphone" required>
                    </div>

                    <div class="groupe">
                        <label for="reference_recherche">
                            Référence de réservation
                        </label>
                        <input type="text" id="reference_recherche"
                               name="reference_recherche" maxlength="40"
                               placeholder="Ex. : SV-20261011-ABC123" required>
                    </div>

                    <button type="submit" class="bouton bouton-secondaire">
                        Rechercher mon billet
                    </button>
                </form>
            </section>
        </section>
    </div>
</main>

<footer class="pied-page">
    <p><strong>SamaVoyage</strong> — Dakar ⇄ Ziguinchor</p>
    <p>Prototype de réservation avec paiement simulé.</p>
</footer>

<script>
const tarifs = <?= json_encode($tarifs, JSON_UNESCAPED_UNICODE) ?>;
const categorie = document.getElementById('categorie_passager');
const nombrePlaces = document.getElementById('nombre_places');
const montantTotal = document.getElementById('montant-total');

function actualiserMontant() {
    const prix = Number(tarifs[categorie.value] || 0);
    const quantite = Number(nombrePlaces.value || 1);

    montantTotal.textContent =
        new Intl.NumberFormat('fr-FR').format(prix * quantite) + ' FCFA';
}

categorie.addEventListener('change', actualiserMontant);
nombrePlaces.addEventListener('change', actualiserMontant);
actualiserMontant();
</script>

</body>
</html>