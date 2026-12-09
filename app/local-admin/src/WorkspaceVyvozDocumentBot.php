<?php
declare(strict_types=1);

require_once __DIR__.'/Vitrine.php';

final class WorkspaceVyvozDocumentBot {
    public const LOGIN = 'integration-vyvoz-documents';
    public const PASSWORD_DISABLED = '!vyvoz-document-bot';
    public const KEY_FILE = 'vyvoz-document-bot.sha256';

    private const MARKS = ['AO','AP','AQ','AR'];
    private const MATCH_FIELDS = ['A','D','F','H','O','P'];
    private const WRITABLE_STATUSES = ['', 'в пути', 'сдал', 'выгрузили', 'сдан', 'загружен'];
    private const REQUEST_PREFIX = 'vyvoz-document-bot:';

    private static ?array $actor = null;

    public static function actor(): ?array {
        return self::$actor;
    }

    public static function route(string $path): never {
        $key=$_SERVER['HTTP_X_DLTK_DOCUMENT_BOT_KEY']??'';
        $expected=trim((string)@file_get_contents(private_dir().'/'.self::KEY_FILE,false,null,0,66));
        if (!preg_match('/^[a-f0-9]{64}$/D',$key) || !hash_equals($expected,hash('sha256',$key))) {
            throw new ApiError('invalid_bot_key','Ключ бота недействителен.',401);
        }
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST') {
            header('Allow: POST');
            throw new ApiError('method','Метод не поддерживается.',405);
        }
        if ($_GET || strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'',2)[0]))!=='application/json') {
            throw new ApiError('invalid_body','Передайте JSON без параметров в адресе.');
        }
        $account=wquery('SELECT id,password_hash FROM users WHERE login=?',[self::LOGIN])->fetch();
        $actor=$account && $account['password_hash']===self::PASSWORD_DISABLED ? workspace_user((int)$account['id']) : null;
        if (!$actor || !$actor['active'] || $actor['access_paused']) {
            throw new ApiError('bot_account_unavailable','Доступ бота приостановлен.',403);
        }
        self::$actor=$actor;
        $body=wbody();
        $container=self::container($body['container']??null);
        if (!preg_match('/^[A-Z]{4}[0-9]{7}$/D',$container)) {
            throw new ApiError('invalid_container','Укажите полный номер контейнера из H.');
        }
        if ($path===VYVOZ_DOCUMENT_BOT_LOOKUP) {
            if (array_keys($body)!==['container']) throw new ApiError('invalid_body','Передайте только номер контейнера.');
            json_response(self::lookup($container,$expected));
        }
        json_response(self::save($body,$container,$expected));
    }

    private static function container(mixed $value): string {
        return is_string($value) && strlen($value)<=64
            ? strtoupper(preg_replace('/[-\s\p{Z}]+/u','',$value)??'') : '';
    }

    private static function matchesContainer(array $row,string $container): bool {
        return empty($row['tripManualGrey']) && self::container($row['values']['H']??null)===$container;
    }

    private static function hasWritableStatus(array $row): bool {
        return in_array(vitrine_status_key($row['values']['A']??''),self::WRITABLE_STATUSES,true);
    }

    private static function selection(array $row,string $secret): string {
        $match=array_intersect_key($row['values'],array_fill_keys(self::MATCH_FIELDS,true));
        $values=array_intersect_key($row['values'],array_fill_keys(self::MARKS,true));
        $revisions=array_map(static fn(string $column): int=>$row['edits'][$column]['revision']??0,self::MARKS);
        return hash_hmac('sha256',wjson([$row['recordId'],$match,$values,$revisions,$row['baseHash']]),$secret);
    }

    private static function lookup(string $container,string $secret): array {
        $db=workspace_db();
        $db->beginTransaction();
        try {
            $table=workspace_table('vyvoz');
            foreach (self::MATCH_FIELDS as $field) workspace_require('field',$field,'view',$table['id']);
            $rows=wquery("SELECT row_num FROM records WHERE table_id=? AND archived=FALSE AND row_num>1
                AND UPPER(REGEXP_REPLACE(JSON_UNQUOTE(JSON_EXTRACT(values_json,'$.H')),'[-[:space:]]+',''))=?
                ORDER BY row_num LIMIT 101",[$table['id'],$container])->fetchAll(PDO::FETCH_COLUMN);
            if (count($rows)>100) throw new ApiError('too_many_trips','Найдено слишком много совпадений по H.',409);
            $candidates=[];
            if ($rows) {
                foreach (vitrine_data(array_map('intval',$rows),table:$table,includeViewOptions:false)['rows'] as $row) {
                    if ($row['recordId']<1 || !self::matchesContainer($row,$container)) continue;
                    $values=$row['values'];
                    $candidates[]=['tripId'=>$row['recordId'],'status'=>$values['A']??'',
                        'canMark'=>self::hasWritableStatus($row),
                        'date'=>workspace_trip_date_key($values['F']??null),'dateText'=>$values['F']??'',
                        'release'=>$values['D']??'','driver'=>$values['P']??'','vehicle'=>$values['O']??'',
                        'selection'=>self::selection($row,$secret)];
                }
            }
            $db->commit();
            return ['container'=>$container,'candidates'=>$candidates];
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            throw $error;
        }
    }

    private static function save(array $body,string $container,string $secret): array {
        $trip=$body['tripId']??null;
        $selection=$body['selection']??null;
        $request=$body['requestId']??null;
        $marks=$body['marks']??null;
        if (array_diff(array_keys($body),['container','tripId','selection','requestId','marks'])
            || !is_int($trip) || $trip<1 || !is_string($selection) || !preg_match('/^[a-f0-9]{64}$/D',$selection)
            || !is_string($request) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/Di',$request)
            || !is_array($marks) || !$marks || array_diff(array_keys($marks),self::MARKS)) {
            throw new ApiError('invalid_bot_marks','Проверьте рейс, запрос и список отметок AO–AR.');
        }
        foreach ($marks as $field=>$value) {
            if ($field==='AR') {
                $date=is_string($value) && preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D',$value)
                    ? vitrine_compact_input($value,'documentDate') : null;
                if (!$date) throw new ApiError('invalid_transfer_date','Передайте действительную дату AR в формате ГГГГ-ММ-ДД.');
                $marks[$field]=$date;
            } elseif ($value!=='да') {
                throw new ApiError('invalid_document_mark','Допустимое значение AO, AP и AQ — «да».');
            }
        }
        ksort($marks);
        $receiptId=self::REQUEST_PREFIX.strtolower($request);
        $payload=hash('sha256',wjson([$container,$trip,$selection,$marks]));
        return workspace_transaction(static function () use ($trip,$container,$selection,$secret,$marks,$receiptId,$payload): array {
            $actor=workspace_current_user()['id'];
            $cached=wquery('SELECT result FROM request_deduplication WHERE user_id=? AND request_id=?',[$actor,$receiptId])->fetchColumn();
            if ($cached!==false) {
                $receipt=json_decode($cached,true,512,JSON_THROW_ON_ERROR);
                if ($receipt['payload']!==$payload) {
                    throw new ApiError('request_id_conflict','Идентификатор уже использован для другого запроса.',409);
                }
                return $receipt['result'];
            }
            $table=workspace_table('vyvoz');
            foreach (self::MATCH_FIELDS as $field) workspace_require('field',$field,'view',$table['id']);
            $number=wquery('SELECT row_num FROM records WHERE id=? AND table_id=? AND archived=FALSE AND row_num>1 FOR UPDATE',
                [$trip,$table['id']])->fetchColumn();
            $row=$number===false ? null : (vitrine_data([(int)$number],table:$table,includeViewOptions:false)['rows'][0]??null);
            if (!$row || $row['recordId']!==$trip || !self::matchesContainer($row,$container) || !self::hasWritableStatus($row)) {
                throw new ApiError('trip_not_eligible','Рейс больше не подходит для записи. Повторите поиск.',409);
            }
            if (!hash_equals(self::selection($row,$secret),$selection)) {
                throw new ApiError('trip_changed','Рейс или отметки изменились. Повторите поиск.',409);
            }
            $result=['tripId'=>$trip,'marks'=>[]];
            foreach ($marks as $field=>$value) {
                workspace_require('field',$field,'view',$table['id']);
                workspace_require('field',$field,'edit',$table['id']);
                $current=$row['values'][$field]??'';
                $revision=$row['edits'][$field]['revision']??0;
                if ($current===$value) {
                    $result['marks'][$field]='unchanged';
                    continue;
                }
                if ($current!=='' && !self::botWrote($trip,$field,$revision,$actor)) {
                    $result['marks'][$field]='protected';
                    continue;
                }
                vitrine_store(['action'=>'save','row'=>(int)$number,'column'=>$field,'value'=>$value,'revision'=>$revision,
                    'reset'=>false,'original'=>$row['originalValues'][$field]??'','currentValue'=>$current,
                    'requestId'=>$receiptId.':'.$field],table:$table);
                $result['marks'][$field]='saved';
            }
            wquery('INSERT INTO request_deduplication VALUES(?,?,?)',[$actor,$receiptId,wjson(['payload'=>$payload,'result'=>$result])]);
            return $result;
        },true);
    }

    private static function botWrote(int $trip,string $field,int $revision,int $actor): bool {
        $last=wquery("SELECT actor_id,request_id FROM change_history WHERE record_id=? AND field_key=?
            AND category='cell' ORDER BY id DESC LIMIT 1",[$trip,$field])->fetch();
        if (!$last || (int)$last['actor_id']!==$actor ||
            !str_starts_with((string)$last['request_id'],self::REQUEST_PREFIX)) return false;
        $saved=wquery('SELECT result FROM request_deduplication WHERE user_id=? AND request_id=?',
            [$actor,$last['request_id']])->fetchColumn();
        return $saved!==false && (json_decode($saved,true,512,JSON_THROW_ON_ERROR)['revision']??null)===$revision;
    }
}
