<?php
declare(strict_types=1);

function kontur_document_json(?string $value): array {
    return $value===null ? [] : json_decode($value,true,64,JSON_THROW_ON_ERROR);
}

function kontur_document_label(string $key): string {
    return [
        'date'=>'Дата', 'number'=>'Номер', 'name'=>'Наименование', 'fullName'=>'ФИО',
        'firstName'=>'Имя', 'lastName'=>'Фамилия', 'middleName'=>'Отчество', 'inn'=>'ИНН', 'kpp'=>'КПП',
        'id'=>'ID', 'type'=>'Тип', 'role'=>'Роль', 'status'=>'Статус', 'phone'=>'Телефон',
        'address'=>'Адрес', 'weight'=>'Вес', 'description'=>'Описание', 'isTrashed'=>'Удалён',
        'driver'=>'Водитель', 'vehicle'=>'Транспорт', 'isTest'=>'Тестовая запись',
        'created'=>'Дата создания', 'lastModified'=>'Последнее изменение',
        'organizations'=>'Организации', 'routePoints'=>'Пункты маршрута', 'availableActions'=>'Доступные действия',
        'waybillDocument'=>'Транспортная накладная', 'signingOperationInfo'=>'Сведения о подписании',
        'createdAt'=>'Создан', 'vehicleNumber'=>'Госномер', 'DocumentDate'=>'Дата документа',
        'DocumentNumber'=>'Номер документа', 'MessageId'=>'ID сообщения', 'EntityId'=>'ID документа',
    ][$key]??$key;
}

function kontur_document_text(mixed $value,string $key=''): string {
    if ($value===null) return '';
    if (is_bool($value)) return $value ? 'Да' : 'Нет';
    if (!is_array($value)) {
        if ($key==='date' && is_string($value) && preg_match('/^(\\d{4})-(\\d{2})-(\\d{2})(?:T|$)/D',$value,$date)) {
            return $date[3].'.'.$date[2].'.'.$date[1];
        }
        return (string)$value;
    }
    $list=array_is_list($value);
    $parts=[];
    foreach ($value as $name=>$item) {
        $part=kontur_document_text($item,(string)$name);
        if ($part==='') continue;
        $parts[]=$list ? $part : kontur_document_label((string)$name).' — '.$part;
    }
    return implode(' · ',$parts);
}

function kontur_document_xml_element(DOMElement $element,int &$remainingNodes): ?array {
    if (--$remainingNodes<0) return null;
    $fields=[];
    foreach ($element->attributes as $attribute) {
        if (--$remainingNodes<0) return null;
        $fields['@'.$attribute->nodeName]=$attribute->value;
    }
    foreach ($element->childNodes as $child) {
        if ($child instanceof DOMElement) {
            $nested=kontur_document_xml_element($child,$remainingNodes);
            if ($nested===null) return null;
            $fields[$child->nodeName][]=$nested;
        } elseif ($child instanceof DOMText && trim($child->nodeValue)!=='') {
            if (--$remainingNodes<0) return null;
            $fields['#текст'][]=$child->nodeValue;
        }
    }
    return $fields;
}

function kontur_document_archive_xml(?string $path): array {
    if ($path===null || !is_readable($path)) return [];
    $zip=new ZipArchive();
    if ($zip->open($path,ZipArchive::RDONLY)!==true) return [];
    $files=[];
    $remainingBytes=4*1024*1024;
    $remainingNodes=20000;
    try {
        for ($i=0;$i<$zip->numFiles;++$i) {
            $entry=$zip->statIndex($i);
            if (!$entry || !str_ends_with(mb_strtolower($entry['name']),'.xml') || $entry['size']===0) continue;
            $name=$entry['name'];
            if (count($files)===64) {
                $files[]=['данные'=>'Остальные XML доступны в исходном ZIP'];
                break;
            }
            $fallback=['файл'=>$name,'данные'=>'XML доступен в исходном ZIP'];
            if ($entry['size']>min(2*1024*1024,$remainingBytes) || $remainingNodes<=0) {
                $files[]=$fallback;
                continue;
            }
            $remainingBytes-=$entry['size'];
            $raw=$zip->getFromIndex($i);
            $doc=new DOMDocument();
            if ($raw===false || !@$doc->loadXML($raw,LIBXML_NONET) || $doc->doctype!==null || !$doc->documentElement) {
                $files[]=$fallback;
                continue;
            }
            $root=$doc->documentElement;
            $fields=kontur_document_xml_element($root,$remainingNodes);
            $files[]=$fields===null ? $fallback : ['файл'=>$name,'поля'=>[$root->nodeName=>$fields]];
        }
        return $files;
    } finally {
        $zip->close();
    }
}
