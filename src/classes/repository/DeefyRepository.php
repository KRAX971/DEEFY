<?php
namespace  iutnc\deefy\repository;

use Exception;
use PDO;
use iutnc\deefy\audio\lists\Playlist;
use iutnc\deefy\audio\tracks\AudioTrack;
use iutnc\deefy\audio\tracks\AlbumTrack;
use iutnc\deefy\audio\tracks\PodcastTrack;

class DeefyRepository{
    private PDO $pdo;
    private static ?DeefyRepository $instance = null;
    private static array $config = [];

    private function __construct(array $conf){
        $port = $conf['port'] ?? 1521;
        $dsn = "oci:dbname=(DESCRIPTION=(ADDRESS=(PROTOCOL=TCP)(HOST={$conf['host']})(PORT={$port}))(CONNECT_DATA=(SID={$conf['database']})));charset=AL32UTF8";

        $this->pdo = new PDO($dsn, $conf['username'], $conf['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_PERSISTENT => false,PDO::ATTR_CASE => PDO::CASE_LOWER]);
    }


    public static function setConfig(string $file):void{
        $conf = parse_ini_file($file);
        if($conf===false){
            throw new Exception("erreur de lecture fichier config: $file");
        }
        self::$config = $conf;
    }

    public static function getInstance(): DeefyRepository {
        if (self::$instance === null) {
            if (empty(self::$config)) {
                throw new Exception("initialisé avec setConfig()");
            }
            self::$instance = new DeefyRepository(self::$config);
        }
        return self::$instance;
    }
    public function findAllPlaylists(): array {
        $stmt = $this->pdo->query("SELECT id, nom FROM playlist");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findPlaylistById(int $id): ?Playlist{
        $stmt = $this->pdo->prepare("SELECT id, nom FROM playlist WHERE id = :id");
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $playlist = new Playlist($row['nom']);
        $playlist->setId($row['id']);
        $stmtTracks=$this->pdo->prepare("SELECT t.id AS id, t.titre AS titre, t.genre AS genre, t.duree AS duree, 
                   t.filename AS filename, t.type AS type, t.artiste_album AS artiste_album, 
                   t.titre_album AS titre_album, t.annee_album AS annee_album, 
                   t.numero_album AS numero_album, t.auteur_podcast AS auteur_podcast, 
                   t.date_posdcast AS date_posdcast
                    FROM track t
                    JOIN playlist2track p2t ON t.id = p2t.id_track
                    WHERE p2t.id_pl = :id_pl
                    ORDER BY p2t.no_piste_dans_liste ASC
        ");
        $stmtTracks->execute(['id_pl' => $id]);
        $pistes=[];
        while ($rowTrack = $stmtTracks->fetch(PDO::FETCH_ASSOC)) {
            $pistes[] = $this->creerPiste($rowTrack);
        }
        $playlist->ajouterPistes($pistes);
        return $playlist;
    }
    /**
     * fonction qui retourn l'id en inserant dans la table voulu
     * @param string $sql
     * @param array $params
     * @return int, id de la ligne insere
     */
    public function insertReturnId(string $sql, array $params): int {
        $stmt = $this->pdo->prepare($sql);
        //pour chaque parametre on met la valeur
        foreach ($params as $cle => $valeur) {
            $stmt->bindValue($cle, $valeur);
        }
        $id = 0;
        $stmt->bindParam(':id', $id,PDO::PARAM_INT | PDO::PARAM_INPUT_OUTPUT,32);
        $stmt->execute();
        return (int) $id;
    }

    /**
     * fonctionnalité 4: ajoute une playlist cree
     * @param Playlist $playlist
     * @param int $idUser
     * @return void
     * @throws Exception
     */
    public function addPlaylist(Playlist $playlist): void {
        $this->pdo->beginTransaction();
        try{

            //insert de la playlist
            $idPlaylist = $this->insertReturnId(
                "INSERT INTO playlist (nom) VALUES (:nom) RETURNING id INTO :id",
                [':nom' => $playlist->nom]);


            $this->pdo->commit();
            $playlist->setId($idPlaylist);
        } catch (Exception $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * fonctionalité 3: ajoute une piste dans une playlist
     * @param int $idPlaylist
     * @param AudioTrack $piste
     * @return void
     * @throws Exception
     */
    public function addTrackPlaylist(int $idPlaylist, AudioTrack $piste): void {
        $this->pdo->beginTransaction();
        try{

            if ($piste instanceof PodcastTrack) {
                $type = 'P';
            } elseif ($piste instanceof AlbumTrack) {
                $type = 'A';
            }else{
                throw new Exception("piste inconnue");
            }

            $idTrack = $this->insertReturnId(
                "INSERT INTO track (titre, genre, duree, filename, type, artiste_album, auteur_podcast)
                VALUES (:titre, :genre, :duree, :filename, :type, :artiste, :auteur)
                RETURNING id INTO :id",
                [
                    ':titre'    => $piste->titre,
                    ':genre'    => $piste->genre,
                    ':duree'    => $piste->duree ?? 0,
                    ':filename' => $piste->nomFichier,
                    ':type'     => $type,
                    ':artiste'  => $type === 'A' ? $piste->artiste : null,
                    ':auteur'   => $type === 'P' ? $piste->auteur : null,
                ]
            );
            //insert le numero dans la piste
            //COALESCE empeche pour la premiere valeur d'etre null
            $stmt = $this->pdo->prepare(
                "SELECT COALESCE(MAX(no_piste_dans_liste),0)+1
                FROM playlist2track 
                WHERE id_pl = :id_pl");
            $stmt->execute([':id_pl' => $idPlaylist]);
            $noPiste = $stmt->fetchColumn();

            $stmt = $this->pdo->prepare(
                "INSERT INTO playlist2track (id_pl, id_track, no_piste_dans_liste) 
                VALUES (:id_pl, :id_track, :no_piste_dans_liste)"
            );
            $stmt->execute([':id_pl' => $idPlaylist, ':id_track' => $idTrack, ':no_piste_dans_liste' => $noPiste]);

            $this->pdo->commit();
        }catch(Exception $e){
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * cree une piste a partir d'une ligne de la table track
     * utiliser pour eviter les erreurs quand null a des valeurs pas donnée
     * @param array $rows
     * @return AudioTrack
     */
    public function creerPiste(array $row):AudioTrack{
        if ($row['type'] === 'A') {
            $piste = new AlbumTrack($row['titre'], $row['filename']);
            if ($row['artiste_album'] !== null) {
                $piste->setArtiste($row['artiste_album']);
            }
            if ($row['titre_album'] !== null) {
                $piste->setTitreAlbum($row['titre_album']);
            }
            $piste->setAnneeAlbum((int) $row['annee_album']);
            $piste->setNumeroAlbum((int) $row['numero_album']);
        }else{
            $piste = new PodcastTrack($row['titre'], $row['filename']);
            if ($row['auteur_podcast'] !== null) {
                $piste->setAuteur($row['auteur_podcast']);
            }
        }
        if ($row['genre'] !== null) {
            $piste->setGenre($row['genre']);
        }
        $piste->setDuree((int) $row['duree']);
        return $piste;
    }
}