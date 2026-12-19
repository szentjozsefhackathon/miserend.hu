<?php

namespace Html;

use Illuminate\Database\Capsule\Manager as DB;

class UploadImage extends Html {

    public $tid;
    public $church;
    public $pageDescription;
    public $uploadLimits;
    public $photo;

    /** #946: a feltöltött kép jóváhagyásra fog-e várni (a látogató jogai szerint). */
    public bool $fuggoLesz = false;

    /** @var class-string<\Eloquent\Photo> a tesztek ideiglenes képkönyvtárához cserélik */
    protected string $photoOsztaly = \Eloquent\Photo::class;

    public function __construct($path) {
        $this->tid = $path[0];
        $this->church = \Eloquent\Church::find($this->tid);
        // #946: eddig semmi nem nézte, létezik-e a templom — a feltöltés a semmibe ment.
        if (!$this->church) {
            throw new \Exception('Nincs ilyen templom.');
        }
        $this->pageDescription = 'új kép feltöltése';

        // #946: az űrlap előre megmondja, ha a kép jóváhagyásra fog várni.
        global $user;
        $this->fuggoLesz = \Eloquent\Photo::kezdoAllapot($user, $this->church) === \Eloquent\Photo::FUGGO;

        // Get PHP upload limits
        $this->uploadLimits = $this->getUploadLimits();

        // #391: közvetlen $_REQUEST helyett a \Request:: olvasás.
        if (\Request::get('upload') !== false) {
            // #873: a feltöltés fájlt ír a lemezre és sort a `photos` táblába — POST + token.
            \Csrf::guard();
            $this->ajax();
            exit;
        }
    }

    private function getUploadLimits() {
        // Get various PHP upload settings
        $upload_max_filesize = ini_get('upload_max_filesize');
        $post_max_size = ini_get('post_max_size');
        $memory_limit = ini_get('memory_limit');
        $max_file_uploads = ini_get('max_file_uploads');
        
        // Convert to bytes for comparison
        $upload_max_bytes = $this->convertToBytes($upload_max_filesize);
        $post_max_bytes = $this->convertToBytes($post_max_size);
        $memory_limit_bytes = $this->convertToBytes($memory_limit);
        
        // The effective limit is the smallest of upload_max_filesize and post_max_size
        $effective_limit_bytes = min($upload_max_bytes, $post_max_bytes);
        
        $final_limit_bytes = $effective_limit_bytes;
        
        return [
            'upload_max_filesize' => $upload_max_filesize,
            'upload_max_bytes' => $upload_max_bytes,
            'post_max_size' => $post_max_size,
            'post_max_bytes' => $post_max_bytes,
            'memory_limit' => $memory_limit,
            'memory_limit_bytes' => $memory_limit_bytes,
            'max_file_uploads' => $max_file_uploads,
            'effective_limit_bytes' => $effective_limit_bytes,
            'final_limit_bytes' => $final_limit_bytes,
            'final_limit_mb' => round($final_limit_bytes / 1024 / 1024, 2)
        ];
    }
    
    private function convertToBytes($val) {
        $val = trim($val);
        $last = strtolower($val[strlen($val)-1]);
        $val = (int) $val;
        switch($last) {
            case 'g':
                $val *= 1024;
            case 'm':
                $val *= 1024;
            case 'k':
                $val *= 1024;
        }
        return $val;
    }

    function ajax() {
        try {
            global $user;
            // Fájl nélküli kérésre is értelmes hiba („No file was uploaded."), ne TypeError.
            $fajl = $_FILES["FileInput"] ?? ['error' => UPLOAD_ERR_NO_FILE];
            $response = $this->feltoltes($fajl, $user, (string) \Request::Text('description'));

            header('Content-Type: application/json');
            echo json_encode($response);
            exit;

        } catch (\Exception $e) {
            // Set JSON response header for errors too
            header('Content-Type: application/json');
            http_response_code(400); // Changed from 500 to 400 (Bad Request)
            
            /*
             * #893: a válaszban NINCS `debug_info`. Eddig a fájlnév, a sorszám és a
             * TELJES hívási lánc kiment a böngészőbe — bárkinek, aki elő tud idézni egy
             * hibát. Ugyanaz a szivárgás, mint amit a #860-ban kivettünk innen. Az ok
             * továbbra is megvan, csak ott, ahol való: az alábbi naplósorban.
             */
            $errorResponse = [
                'success' => false,
                'error' => true,
                'text' => $e->getMessage(),
                'message' => 'Hiba történt a feltöltés során: ' . $e->getMessage(),
            ];
            
            // Log the error for debugging
            error_log("HTML Upload Error: " . $e->getMessage() . " in " . $e->getFile() . ":" . $e->getLine());
            
            echo json_encode($errorResponse);
            exit;
        }
    }

    /**
     * #946: a feltöltés és a válasz — az ajax()-tól külön, mert az kiír és kilép.
     *
     * A feltöltő a munkamenet felhasználója: a webes űrlap a saját oldalunkról jön, CSRF-
     * tokennel (az API-nál ez nem így van, ott csak a token azonosít). Írási jog nélkül a
     * kép jóváhagyásra vár (Photo::feltolt()): a válaszban sincs róla kép, mert a feltöltő a
     * függő kép előnézetét nem nyithatja meg. Az értesítés is a modellben van, hogy az API-s
     * feltöltés se maradjon néma.
     */
    public function feltoltes(array $fajl, \User $feltolto, string $leiras): array {
        $tid = \Request::IntegerRequired('tid');
        if ($tid != $this->tid) {
            throw new \Exception("The church.id of the page and the form are not the same.");
        }

        $photo = $this->photoOsztaly::feltolt($fajl, $this->church, $feltolto, htmlspecialchars($leiras));
        $this->photo = $photo;

        if ($photo->isPending()) {
            $uzenet = 'Köszönjük! A kép jóváhagyás után jelenik meg a templom oldalán.';
            return [
                'success' => true,
                'status' => $photo->status,
                'message' => $uzenet,
                'photo_id' => $photo->id,
                'html' => $uzenet,
            ];
        }
        return [
            'success' => true,
            'status' => $photo->status,
            'message' => 'Siker! Feltöltöttük. Jöhet a következő!',
            'image_url' => $photo->smallUrl,
            'photo_id' => $photo->id,
            'html' => "Siker! Feltöltöttük. Jöhet a következő!<br/><img src='" . $photo->smallUrl . "' class='img-thumbnail' style='max-width: 200px;'>"
        ];
    }

}
