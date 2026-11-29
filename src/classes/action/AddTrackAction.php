<?php
declare(strict_types=1);

namespace iutnc\deefy\action;
use iutnc\deefy\audio\tracks\AlbumTrack;
use iutnc\deefy\audio\tracks\PodcastTrack;
use iutnc\deefy\exception\InvalidPropertyValueException;
use iutnc\deefy\render\AudioListRenderer;
use iutnc\deefy\render\Renderer;
use iutnc\deefy\repository\DeefyRepository;

class AddTrackAction extends Action {

    public function execute(): string {
        if (!isset($_SESSION['playlist'])) {
            return <<<HTML
                    <p>Choisir ou créer d'abord une playlist.</p>
                    <p><a href="?action=playlists">Mes playlists</a> 
                    |
                    <a href="?action=add-playlist">Créer une playlist</a></p>
                    HTML;

        }
        $playlist = unserialize($_SESSION['playlist'], ['allowed_classes' => true]);


        $nom = htmlspecialchars($playlist->nom, ENT_QUOTES, 'UTF-8');
        if ($this->http_method === 'GET') {
            return <<<HTML
                    <h3>Ajout dans $nom</h3>
                    <h2>Ajouter un podcast</h2>
                    <form method="post" action="?action=add-track">
                        <p><input type="text" maxlength="100" name="titre-podcast" placeholder="Titre" required></p>
                        <p><input type="text" maxlength="100" name="auteur-podcast" placeholder="Auteur"></p>
                        <p><input type="number" max="999" name="duree-podcast" placeholder="Durée (secondes)" min="0"></p>
                        <p><input type="text" maxlength="100" name="fichier-podcast"  placeholder="Nom du fichier (ex: ep1.mp3)" required></p>
                        <button type="submit" name="btn-podcast">Ajouter</button>
                    </form>
                    <h2>Ajouter une musique</h2>
                    <form method="post" action="?action=add-track">
                        <p><input type="text" maxlength="100" name="titre-track" placeholder="Titre" required></p>
                        <p><input type="text" maxlength="30" name="auteur-track" placeholder="Auteur"></p>
                        <p><input type="number" max="999" name="duree-track" placeholder="Durée (secondes)" min="0"></p>
                        <p><input type="text" maxlength="100" name="fichier-track" placeholder="Nom du fichier (ex: ep1.mp3)" required></p>
                        <button type="submit" name="btn-track">Ajouter</button>
                    </form>
                    HTML;
        }

        //regarde quel formulaire
        if (isset($_POST['btn-podcast'])) {
            $type = 'podcast';
        } elseif (isset($_POST['btn-track'])) {
            $type = 'track';
        } else {
            return <<<HTML
                    <p>Erreur formulaire.</p>
                    <p><a href="?action=add-track">Retour</a></p>
                    HTML;
        }

        $titre= trim($_POST["titre-$type"]);
        $auteur= trim($_POST["auteur-$type"] ?? '');
        $duree=  (int) ($_POST["duree-$type"] ?? 0) ;
        $fichier= basename(trim($_POST["fichier-$type"]));

        //change entre auteur et artiste en fonction du type de la piste
        if ($type === "podcast") {
            $piste = new PodcastTrack($titre, $fichier);
            if ($auteur !== '') {
                $piste->setAuteur($auteur);
            }
        } else {
            $piste = new AlbumTrack($titre, $fichier);
            if ($auteur !== '') {
                $piste->setArtiste($auteur);
            }
        }
        $piste->setDuree(max(0, $duree));

        //ajoute la piste dans la playlist et en bdd
        DeefyRepository::getInstance()->addTrackPlaylist((int) $playlist->id, $piste);
        $playlist->ajouterPiste($piste);
        $_SESSION['playlist'] = serialize($playlist);

        $renderer = new AudioListRenderer($playlist);
        return $renderer->render(Renderer::LONG)
            . '<p><a href="?action=add-track">Ajouter encore une piste</a></p>';
    }
}
