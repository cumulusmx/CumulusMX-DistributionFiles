<?php
$last_Modified="2026/12/12 12:26:59";
/*
******** PHP Upload script for Cumulus MX ********

Use as an alternative to FTP/SFTP upload of data

Mark Crossley - 2023-2026

*/

// *** YOU NEED TO CHANGE THIS VALUE *********
// My upload secret                          *
$secret = 'change_this_to_the_value_in_CMX';
//                                           *
// *******************************************

// limitPath: restricts the upload script to placing files in the same folder structure as the script resides
// Setting this to false allows the script to attempt to write anywhere in your filesystem that it has permission
$limitPath = true;

// blockScripts: prevents the upload of server-side script/config files (.php, .phtml, .htaccess, .user.ini etc)
// Cumulus MX never needs to upload these, so only set this to false if you upload your own PHP files via Extra Files
$blockScripts = true;

// logs additional information to the responses sent back to CMX, do not enable unless asked
$debug = false;


// *****************************************
// *** DO NOT CHANGE ANYTHING BELOW HERE ***
// *****************************************

// Maximum size of the data we accept, both as received and after decompression (10 MB)
const MAX_DATA_SIZE = 10485760;

ob_start();

set_exception_handler(function($ex) {
    global $debug;
    echo "\nException occurred!\n";
    if ($debug) {
        echo $ex->getMessage(), "\n";
    }
    exitCode(500);
});

// make sure relative paths are resolved against the folder this script lives in
chdir(__DIR__);

if ($secret === 'change_this_to_the_value_in_CMX') {
    exitCode(500, 'You must change the default secret');
}

// first check for GET/POST
if ($_SERVER['REQUEST_METHOD'] === 'GET' && !isset($_SERVER["HTTP_DATA"])) {
    // used for testing the compression response
?>
<html>
    <body>
        Welcome to upload.php<br>
<?php
    echo "Version: $last_Modified<br>";
    echo "Engine : " . phpversion() . "<br>";
    echo str_repeat("xx xx", 1000), "<br>\n";
?>
    </body>
</html>
<?php
    exit;
} elseif ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_SERVER["HTTP_DATA"])) {
    // We have data in the GET header
} elseif ($_SERVER['REQUEST_METHOD'] != 'POST') {
    exitCode(500, 'Error: Must use GET or POST method');
}

// All our responses are plain text - stops any echoed header values being interpreted as HTML
header('Content-Type: text/plain; charset=utf-8');

// ---------------------------------------------------------------
// Get all the mandatory data we need from the POST message
// Nothing in this section touches the file system - we have not
// authenticated the request yet
// ---------------------------------------------------------------

// We need a timestamp to check the signature and validity
$receivedTime = $_SERVER['REQUEST_TIME'];
$rawTsHeader = getHeader('HTTP_TS');
if ($rawTsHeader === null || trim((string)$rawTsHeader) === '') {
    if (getHeader('HTTP_CONTENT_ENCODING') !== null) {
        exitCode(200, 'Compression probe acknowledged');
    }
    exitCode(422, 'Error: No timestamp supplied');
}

$requestTime = (int)trim((string)$rawTsHeader);

// The signature to test
$signatureSent = getHeader('HTTP_SIGNATURE');
if ($signatureSent === null) {
    exitCode(422, 'Error: No signature supplied');
}

if (abs($receivedTime - $requestTime) > 20) {
    $msg = "Error: TimeStamp is out of date\n" .
        "Data TS   = $requestTime\n" .
        "Server TS = $receivedTime\n";
    exitCode(422, $msg);
}

$name = getHeader('HTTP_FILE');
if ($name === null || $name === '') {
    exitCode(422, 'Error: No filename');
}

// check the file name is acceptable - a purely textual check, no file system changes
if (($err = checkFileName($name)) !== null) {
    exitCode(422, $err);
}

$binary = getHeader('HTTP_BINARY');
if ($binary !== '0' && $binary !== '1') {
    exitCode(422, "Error: Invalid header BINARY = $binary");
}

// Now what are we doing with the file?
$action = getHeader('HTTP_ACTION');
if ($action === null) {
    exitCode(422, 'Error: No action supplied');
} else if ($action !== 'replace' && $action !== 'append') {
    exitCode(422, "Error: Invalid header ACTION = $action");
}

// set to 'logfile' for appending CSV log file data, 'json' for incremental Graph files
if ($action == 'append') {
    $fileType = getHeader('HTTP_FILETYPE', 'json');
    if ($fileType !== 'logfile' && $fileType !== 'json') {
        exitCode(422, 'Error: Invalid file type = '. $fileType);
    }
}

// If appending - get the earlist timestamp - JS timestamps overflow PHP int!
if ($action === 'append' && $fileType === 'json') {
    $oldestHeader = getHeader('HTTP_OLDEST');
    if ($oldestHeader === null || $oldestHeader === '') {
        exitCode(422, 'Error: No oldest timestamp for appending to JSON file');
    }
    $oldestTs = (float)$oldestHeader;
}

// If appending to a log file, get the expected existing file length (in lines)
if ($action === 'append' && $fileType === 'logfile') {
    $linecountHeader = getHeader('HTTP_LINECOUNT');
    if ($linecountHeader === null) {
        exitCode(422, 'Error: No line count for appending to log file');
    }
    $linecount = (int)$linecountHeader;
}

$utf8 = getHeader('HTTP_UTF8', '1');
if ($utf8 != '0' && $utf8 != '1') {
    // default to UTF-8 as before if not supplied
    $utf8 = '1';
}

// Get the data
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $data = getHeader('HTTP_DATA');
    if ($data === null) {
        exitCode(422, 'Error: No data sent');
    }
    // ALL (binary and text) GET data is encoded, only decode text before signature check
    if ($binary === '0') {
        $data = base64_decode($data);
        if ($data === false) {
            exitCode(422, 'Error: Invalid base64 data');
        }
    }
} else {
    // First check we are not being bombed with a load of data - read at most one byte over the limit
    $data = file_get_contents('php://input', false, null, 0, MAX_DATA_SIZE + 1);

    if ($data === false || strlen($data) == 0) {
        exitCode(422, 'Error: No data sent');
    } elseif (strlen($data) > MAX_DATA_SIZE) {
        exitCode(413, 'Error: Data size too large');
    }

    $contentEncoding = getHeader('HTTP_CONTENT_ENCODING');
    if ($contentEncoding !== null) {
        if ($contentEncoding == 'br') {
            if (function_exists('brotli_uncompress')) {
                echo "Decompressing Brotli data\n";
                $data = @brotli_uncompress($data, MAX_DATA_SIZE);
            } else {
                exitCode(500, 'Error: Brotli encoding requested but brotli extension is missing');
            }
        } elseif ($contentEncoding == 'gzip') {
            echo "Unzipping data\n";
            $data = @gzdecode($data, MAX_DATA_SIZE);
        } elseif ($contentEncoding == 'deflate') {
            echo "Inflating data\n";
            $data = @gzinflate($data, MAX_DATA_SIZE);
        }

        if ($data === false) {
            exitCode(422, 'Error: Failed to decompress the data, or the decompressed data is too large');
        } elseif (strlen($data) > MAX_DATA_SIZE) {
            exitCode(413, 'Error: Decompressed data size too large');
        }
    }
}

// ---------------------------------------------------------------
// Now we can check the signature sent matches what we calculate
// ---------------------------------------------------------------
$ourSignature = CalculateSignature($secret, $requestTime . $name . $data);
if (!hash_equals($ourSignature, (string)$signatureSent)) {
    $msg = 'Error: Invalid signature';
    if ($debug) {
        // NEVER include our calculated signature in the response
        $msg .= "\nReceived Sig   = $signatureSent\n" .
            "Signature data = " . $requestTime . $name . substr($data, 0, 50);
    }
    exitCode(422, $msg);
}

// ---------------------------------------------------------------
// The request is authenticated from here on
// ---------------------------------------------------------------

if ($debug) {
    foreach ($_SERVER as $key => $value) {
        echo $key, ': ', is_scalar($value) ? $value : json_encode($value), "\n";
    }
    echo 'CWD = '.getcwd()."\n";
    echo "Data received: " . substr($data, 0, 500) ."\n";
}

// check the target path exists, create it if required
$name_dir = pathinfo($name)['dirname'];
if (!is_dir($name_dir)) {
    // try an create it
    echo "Creating folder $name_dir\n";
    if (!mkdir($name_dir, 0755, true)) {
        exitCode(500, "Error: Cannot create required path $name_dir");
    }
}

// now the folder exists, re-check the real path (catches symlinks) is still inside our folder structure
if ($limitPath && !isInsideScriptDir(realpath($name_dir))) {
    exitCode(500, 'Error: Attempting to escape local folder structure');
}

// if the file exists, check the file is writable
if (file_exists($name)) {
    if (!is_writable($name)) {
        exitCode(500, "Error: Target file $name is not writable by this user " . currentUser());
    }
} else {
    if (!touch($name)) {
        exitCode(500, "Error: Cannot create the target file $name with this user " . currentUser());
    }
}

// change encoding if required
if ($utf8 == '0') {
    if (!function_exists('mb_convert_encoding')) {
        exitCode(500, 'Error: ISO-8859-1 encoding requested but the PHP mbstring extension is missing');
    }
    $data = mb_convert_encoding($data, "ISO-8859-1", "UTF-8");
}

// ---------------------------------------------------------------
// Finally, do the processing
// ---------------------------------------------------------------

// only one upload at a time to any given file - held until the script exits
$lockHandle = AcquireLock($name);

if ($action === 'replace') {
    // do we need to decode a base64 string back to binary data
    echo 'Opening ' . ($binary == '1' ? 'binary' : 'text') . " file $name for replacement\n";
    // Binary POST data is encoded - we send it as text/plain
    if ($binary === '1') {
        $data =  base64_decode($data);
    }
    WriteFile($name, $data, $binary == '1');
    exitCode(200);
} else if ($action === 'append') {
    if ($fileType === 'json') {
        AppendJsondata();
    } else if ($fileType === 'logfile') {
        AppendLogData();
    }
}

exitCode(200);

///////// end of script //////////

// ---------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------

function getHeader(string $headerName, $default = null) {
    return $_SERVER[$headerName] ?? $default;
}

// Textual checks on the requested file name, returns an error message or null if OK
function checkFileName(string $name) {
    global $limitPath, $blockScripts;

    if (strpos($name, "\0") !== false) {
        return 'Error: Invalid file name';
    }

    $normalised = str_replace('\\', '/', $name);

    if ($blockScripts) {
        $base = strtolower(basename($normalised));
        // block executable script extensions anywhere in the name (eg x.php.txt can execute on some Apache configs)
        if (preg_match('/\.(php\d*|phtml|pht|phar|phps|cgi|pl|py|asp|aspx|shtml)(\.|$)/', $base) ||
            in_array($base, ['.htaccess', '.htpasswd', '.user.ini', 'php.ini', 'web.config'], true)) {
            return "Error: Uploading this type of file is not permitted - $name";
        }
    }

    if ($limitPath) {
        // no parent folder references allowed
        if (in_array('..', explode('/', $normalised), true)) {
            return 'Error: Attempting to escape local folder structure';
        }

        // with no '..' segments, the non-existent tail of the path cannot escape,
        // so resolving the existing part is sufficient
        if (!isInsideScriptDir(resolvePath(pathinfo($name)['dirname']))) {
            return 'Error: Attempting to escape local folder structure';
        }
    }

    return null;
}

// Is the given full path the script folder, or below it?
function isInsideScriptDir($path) {
    if ($path === false || $path === null) {
        return false;
    }

    $base = rtrim(__DIR__, '/\\');
    $path = rtrim($path, '/\\');

    if (PHP_OS_FAMILY === 'Windows') {
        $base = strtolower(str_replace('/', '\\', $base));
        $path = strtolower(str_replace('/', '\\', $path));
    }

    return $path === $base || strncmp($path, $base . DIRECTORY_SEPARATOR, strlen($base) + 1) === 0;
}

function currentUser() {
    if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
        $info = posix_getpwuid(posix_geteuid());
        if ($info !== false) {
            return $info['name'];
        }
    }
    return get_current_user();
}

function AppendJsondata() {
    global $data, $name, $debug, $oldestTs;

    // first check we have some data to append!
    $dataObj = json_decode($data, false);

    if (!is_object($dataObj) || count(get_object_vars($dataObj)) == 0) {
        if (!$debug){
            echo "Received data: $data\n";
        }
        exitCode(400, 'No valid JSON data in the received data');
    }

    // next check we have an existing file to append
    // if not then just write the new data to a dest file
    echo "Opening text file $name for appending\n";
    if (!file_exists($name) || filesize($name) === 0) {
        echo "No existing file to append data - $name\n";
        WriteFile($name, $data);
        exitCode(200);
    }

    // read the whole target file - not just the first line, in case it has been reformatted
    $existing = file_get_contents($name);
    if ($existing === false) {
        exitCode(500, "Failed to read file $name");
    }

    $fileObj = json_decode($existing, false);
    $existing = null;

    // no valid data in the dest file
    if (!is_object($fileObj)) {
        echo "No valid JSON data in - $name\n";
        echo "Writing data as a new file\n";
        WriteFile($name, $data);
        exitCode(200);
    }

    if ($debug) {
        echo "New data object:\n";
        var_dump($dataObj);
        echo "\n";
    }

    // latest timestamp across all the series, so an empty first series does not break the check
    $lastNewTs = LastTimestamp($dataObj);
    if ($debug) {
        echo "Last timestamp in data = $lastNewTs\n";
    }
    if ($lastNewTs === null) {
        exitCode(400, 'Error: No timestamped data in the received data');
    }

    $lastExistingTs = LastTimestamp($fileObj);
    if ($debug) {
        echo "Last timestamp in file  = $lastExistingTs\n";
    }

    if ($lastExistingTs !== null && $lastExistingTs >= $lastNewTs) {
        echo "\n";
        exitCode(406, "Error: There is no new data in the upload. Last new [$lastNewTs], last existing data [$lastExistingTs]");
    }

    // remove the old data
    foreach ($fileObj as $key => $val) {
        if (!is_array($val)) {
            continue;
        }

        // $val format is [[ts,val],[ts,val]...] in time order, so find the first entry we keep
        $count = count($val);
        $first = 0;
        while ($first < $count && is_array($val[$first]) && isset($val[$first][0]) && $val[$first][0] < $oldestTs) {
            $first++;
        }

        if ($debug) {
            echo "Processing entry: $key - removing $first old entries\n";
        }

        if ($first > 0) {
            $fileObj->$key = array_slice($val, $first);
        }
    }

    // append the new data
    foreach ($dataObj as $key => $val) {
        if (!is_array($val) || count($val) == 0) {
            continue;
        }

        if ($debug) {
            echo "Appending new data: $key - " . json_encode($val) . "\n";
        }

        // the series may not exist in the file yet
        $existingVal = (isset($fileObj->$key) && is_array($fileObj->$key)) ? $fileObj->$key : [];
        $fileObj->$key = array_merge($existingVal, $val);
    }

    // write the file back again
    $json = json_encode($fileObj);
    if ($json === false) {
        exitCode(500, 'Error: Failed to encode the JSON data - ' . json_last_error_msg());
    }

    echo "Appending text file $name\n";
    WriteFile($name, $json);
}

// Returns the latest timestamp across all the [[ts,val],...] series in the object, or null if there are none
function LastTimestamp($obj) {
    $latest = null;
    foreach ($obj as $val) {
        if (!is_array($val) || count($val) == 0) {
            continue;
        }
        $last = end($val);
        if (is_array($last) && isset($last[0]) && is_numeric($last[0])) {
            if ($latest === null || $last[0] > $latest) {
                $latest = $last[0];
            }
        }
    }
    return $latest;
}

function AppendLogData() {
    global $data, $name, $linecount;

    // first check we have some data to append!
    if ($data == '') {
        exitCode(500, 'No data received');
    }

    // next check we have an existing file to append
    // if not then just write the new data to a dest file
    echo "Opening text file $name for appending\n";
    if (!file_exists($name) || filesize($name) === 0) {
        echo "No existing file to append data - $name\n";
        WriteFile($name, $data);
        exitCode(200);
    }

    // test if the file is already the correct length (lines)
    $file = new \SplFileObject($name);
    while($file->valid()) $file->fgets();
    if ($file->key() > $linecount + 1) {
        exitCode(400, "The file [$name] has [" . $file->key() . "] lines, should be [$linecount]");
    }
    $file = null;

    // append the new data
    AppendFile($name, $data);
}

function CalculateSignature($secret, $data) {
    return hash_hmac('sha256', $data, $secret, false);
}

// Writes the file atomically: the content goes to a temporary file in the same folder, which is then
// renamed over the target, so web clients never see an empty or half written file.
// Falls back to a direct (locked) write if the temp file/rename is not possible, eg the folder is not writable
function WriteFile($filename, $content, $binary=false) {
    if (!is_string($content)) {
        exitCode(500, "Error: No valid content to write to $filename");
    }

    echo 'Writing ' . ($binary ? 'binary': 'text') . " file $filename\n";

    $len = strlen($content);
    $tmp = dirname($filename) . DIRECTORY_SEPARATOR . '.' . basename($filename) . '.' . bin2hex(random_bytes(6)) . '.tmp';

    if (@file_put_contents($tmp, $content) === $len) {
        // keep the permissions of the existing file
        $perms = file_exists($filename) ? (fileperms($filename) & 0777) : (0666 & ~umask());
        @chmod($tmp, $perms);

        if (@rename($tmp, $filename)) {
            echo 'Write complete';
            return;
        }
    }
    @unlink($tmp);

    // fallback to writing the file in place
    $written = file_put_contents($filename, $content, LOCK_EX);
    if ($written !== $len) {
        exitCode(500, "Error: Write failed for file $filename");
    }

    echo 'Write complete';
}

function AppendFile($filename, $content) {
    echo "Writing text file $filename\n";

    $written = file_put_contents($filename, $content, FILE_APPEND | LOCK_EX);
    if ($written !== strlen($content)) {
        exitCode(500, "Error: Append failed for file $filename");
    }

    echo 'Write complete';
}

// Serialises uploads to the same file, so concurrent read-modify-write appends cannot lose data.
// Uses a lock file in the system temp folder so nothing extra appears in the web folders.
// The lock is released automatically when the request ends. If no lock file can be created
// (eg open_basedir restrictions) we carry on without one.
function AcquireLock($filename) {
    $key = realpath($filename);
    if ($key === false) {
        $key = __DIR__ . DIRECTORY_SEPARATOR . $filename;
    }
    if (PHP_OS_FAMILY === 'Windows') {
        $key = strtolower($key);
    }

    $lockPath = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'cmxupload_' . md5($key) . '.lock';
    $fh = @fopen($lockPath, 'c');
    if ($fh === false) {
        return null;
    }
    if (!flock($fh, LOCK_EX)) {
        fclose($fh);
        return null;
    }
    return $fh;
}

function resolvePath($path) {
    if(DIRECTORY_SEPARATOR !== '/') {
        $path = str_replace(DIRECTORY_SEPARATOR, '/', $path);
    }

    // separate any root/drive prefix, so an absolute path is never resolved relative to our folder
    // (realpath('') or realpath('C:') return the current folder)
    $prefix = '';
    if (preg_match('#^([A-Za-z]:)?/#', $path, $m) || preg_match('#^[A-Za-z]:#', $path, $m)) {
        $prefix = rtrim($m[0], '/') . '/';
        $path = substr($path, strlen($m[0]));
    }

    $search = array_values(array_filter(explode('/', $path), function($part) {
        return $part !== '' && $part !== '.';
    }));
    $append = array();
    $match = false;
    while(count($search) > 0) {
        $match = realpath($prefix . implode('/', $search));
        if($match !== false) {
            break;
        }
        array_unshift($append, array_pop($search));
    };
    if($match === false) {
        // nothing resolved - for an absolute path start from the root, otherwise from our folder
        $match = $prefix !== '' ? realpath($prefix) : __DIR__;
        if ($match === false) {
            return false;
        }
        $match = rtrim($match, '/\\');
    }
    if(count($append) > 0) {
        $match .= DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $append);
    }
    return $match;
}

function exitCode($code, $msg=null) {
    http_response_code($code);
    if (null !== $msg) {
        echo $msg;
    }

    if (ob_get_level() > 0) {
        ob_end_flush();
    }

    flush();
    exit;
}
