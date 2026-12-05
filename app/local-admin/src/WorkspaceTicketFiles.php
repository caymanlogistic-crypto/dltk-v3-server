<?php
declare(strict_types=1);

const WORKSPACE_TICKET_FILE_LIMIT = 3;
const WORKSPACE_TICKET_BYTES_LIMIT = 10_000_000;
const WORKSPACE_TICKET_MULTIPART_LIMIT = 11_000_000;
const WORKSPACE_TICKET_IMAGE_TYPES = [
    'png'=>[IMAGETYPE_PNG,'image/png'],
    'jpg'=>[IMAGETYPE_JPEG,'image/jpeg'],
    'jpeg'=>[IMAGETYPE_JPEG,'image/jpeg'],
    'webp'=>[IMAGETYPE_WEBP,'image/webp'],
];

function workspace_ticket_file_type(string $extension, string $contents, string $path): ?string {
    if (isset(WORKSPACE_TICKET_IMAGE_TYPES[$extension])) {
        [$type,$mime] = WORKSPACE_TICKET_IMAGE_TYPES[$extension];
        $image = @getimagesizefromstring($contents);
        return $image && $image[2]===$type && $image[0]>0 && $image[1]>0
            && $image[0]*$image[1]<=40000000 ? $mime : null;
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($contents);
    if ($extension==='pdf') return $mime==='application/pdf' ? $mime : null;
    if (in_array($extension, ['txt','csv'], true)) {
        return in_array($mime, ['text/plain','text/csv','text/tab-separated-values'], true)
            ? 'text/plain' : null;
    }
    $document = match ($extension) {
        'docx'=>'word/document.xml',
        'xlsx'=>'xl/workbook.xml',
        default=>null,
    };
    if ($document===null) return null;
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::RDONLY)!==true) return null;
    try {
        return $zip->locateName('[Content_Types].xml')!==false && $zip->locateName($document)!==false
            ? 'application/octet-stream' : null;
    } finally {
        $zip->close();
    }
}

function workspace_ticket_uploaded_files(): array {
    if (!isset($_FILES['attachments'])) return [];
    $uploads = $_FILES['attachments'];
    $names = $uploads['name'] ?? null;
    if (!is_array($names) || !array_is_list($names) || count($names)>WORKSPACE_TICKET_FILE_LIMIT) {
        throw new ApiError('invalid_attachments', 'К одному тикету можно прикрепить до трёх файлов.');
    }
    $files = [];
    $total = 0;
    foreach ($names as $position=>$name) {
        $error = $uploads['error'][$position] ?? UPLOAD_ERR_NO_FILE;
        if (in_array($error, [UPLOAD_ERR_INI_SIZE,UPLOAD_ERR_FORM_SIZE], true)) {
            throw workspace_ticket_size_error();
        }
        $path = $uploads['tmp_name'][$position] ?? null;
        if ($error!==UPLOAD_ERR_OK || !is_string($name) || !is_string($path) || !is_uploaded_file($path)) {
            throw new ApiError('invalid_attachment', 'Не удалось прочитать файл. Выберите его заново.');
        }
        $contents = file_get_contents($path, false, null, 0, WORKSPACE_TICKET_BYTES_LIMIT+1);
        if (!is_string($contents) || $contents==='') {
            throw new ApiError('invalid_attachment', 'Прикрепите непустой файл.');
        }
        $total += strlen($contents);
        if ($total>WORKSPACE_TICKET_BYTES_LIMIT) {
            throw workspace_ticket_size_error();
        }
        $name = basename(str_replace(chr(92), '/', $name));
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $mime = workspace_ticket_file_type($extension, $contents, $path);
        if ($mime===null) {
            throw new ApiError('invalid_attachment_type', 'Выберите файл PNG, JPG, WebP, PDF, DOCX, XLSX, CSV или TXT.');
        }
        $stem = preg_replace('/[\x00-\x1F\x7F]/u', '', pathinfo($name, PATHINFO_FILENAME)) ?: 'Файл';
        $filename = mb_substr($stem, 0, 170).'.'.$extension;
        $files[] = ['filename'=>$filename,'mime'=>$mime,'sha256'=>hash('sha256', $contents),'contents'=>$contents];
    }
    return $files;
}

function workspace_ticket_size_error(): ApiError {
    $megabytes = intdiv(WORKSPACE_TICKET_BYTES_LIMIT, 1_000_000);
    return new ApiError('attachments_too_large', "Общий размер файлов должен быть не больше $megabytes МБ.", 413);
}

function workspace_ticket_file_response(string $method): never {
    if ($method!=='GET') throw new ApiError('method', 'Метод не поддерживается.', 405);
    $ticketId = workspace_ticket_id($_GET['ticket'] ?? null);
    $position = workspace_ticket_id($_GET['position'] ?? null);
    $userId = workspace_current_user()['id'];
    $file = wquery(
        'SELECT f.filename,f.mime,f.contents FROM workspace_ticket_files f
         INNER JOIN workspace_tickets t ON t.id=f.ticket_id
         WHERE f.ticket_id=? AND f.position=? AND (t.author_id=? OR ?)',
        [$ticketId,$position,$userId,workspace_tickets_can_manage() ? 1 : 0]
    )->fetch();
    if (!$file) throw new ApiError('ticket_file_missing', 'Файл не найден.', 404);
    $inline = str_starts_with($file['mime'], 'image/') && ($_GET['download'] ?? null)!=='1';
    header("Content-Security-Policy: sandbox; default-src 'none'");
    header('Content-Type: '.($inline ? $file['mime'] : 'application/octet-stream'));
    header('Content-Disposition: '.($inline ? 'inline' : 'attachment')."; filename*=UTF-8''".rawurlencode($file['filename']));
    header('Content-Length: '.strlen($file['contents']));
    echo $file['contents'];
    exit;
}
