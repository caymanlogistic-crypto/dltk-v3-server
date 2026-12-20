<?php
declare(strict_types=1);

function workspace_ezz_diadoc_validation_messages(string $body): array {
    $json=json_decode($body,true,16);
    if (is_array($json)) {
        $message=$json['Message']??$json['message']??'';
        $body=is_string($message) ? $message : '';
    }
    // Уведомление собирается из известных полей и причин. Содержимое ответа Диадока в ЛК не выводится.
    preg_match_all('~(?<path>/[\p{L}\d_@\[\]/]+),\s*Message:\s*(?<reason>[^\r\n]+)~u',$body,$matches,PREG_SET_ORDER);
    $messages=[];
    foreach ($matches as $match) {
        $parts=explode('/',preg_replace('/\[\d+\]/','',$match['path']));
        $field=ltrim(end($parts),'@');
        $party=match (true) {
            in_array('СвПрв',$parts,true)=>' перевозчика',
            in_array('СвГО',$parts,true)=>' грузоотправителя',
            default=>'',
        };
        $addressFields=['Кварт'=>'Квартира','Дом'=>'Дом','Корпус'=>'Корпус','Индекс'=>'Индекс',
            'Улица'=>'Улица','Город'=>'Город','КодРегион'=>'Код региона'];
        $addressField=$addressFields[$field]??null;
        $address=match (true) {
            $party!==''=>'юридический адрес'.$party,
            in_array('ПунктПод',$parts,true)=>'адрес подачи автомобиля',
            in_array('АдрПункт',$parts,true)=>'адрес погрузки или выгрузки',
            default=>'адрес в ЭЗЗ',
        };
        $label=$addressField ? $addressField : match ($field) {
            'ИННЮЛ','ИННФЛ','ИНН'=>'ИНН'.$party,
            'КПП'=>'КПП'.$party,
            'Тлф'=>'Телефон'.$party,
            'НомЗак'=>'Номер ЭЗЗ',
            'НомДовер'=>'Номер машиночитаемой доверенности',
            'ДатаДовер'=>'Дата машиночитаемой доверенности',
            default=>null,
        };
        if ($label===null) continue;
        $reason=preg_replace("/'[^']*'/u","''",$match['reason']);
        $explanation=match (true) {
            $field==='Кварт' && in_array('АдрРФ',$parts,true) && str_contains($reason,'MaxLength')=>'длиннее 20 символов',
            str_contains($reason,'MaxLength')=>'длиннее допустимого',
            str_contains($reason,'MinLength')=>'короче допустимого',
            preg_match('/\b(required|missing)\b/i',$reason)===1=>'не заполнено',
            preg_match('/\b(invalid|not valid|not accepted)\b/i',$reason)===1=>'имеет неверный формат',
            default=>null,
        };
        if ($explanation===null) continue;
        $where=match (true) {
            $addressField!==null && $party!==''=>'Проверьте '.$address.' в реквизитах Диадока.',
            $addressField!==null=>'Проверьте '.$address.' в разделе «Маршрут и сроки».',
            default=>'Проверьте это значение перед повтором.',
        };
        $key=$addressField ? $label.' ('.$address.')' : $label;
        $messages[$key]='Поле «'.$label.'»'.($addressField ? ' ('.$address.')' : '').' '.$explanation.'. '.$where;
        if (count($messages)===3) break;
    }
    return array_values($messages);
}

function workspace_ezz_diadoc_error_message(IntegrationServiceError $error): string {
    if ($error->validationBody!==null) {
        $messages=workspace_ezz_diadoc_validation_messages($error->validationBody);
        if ($messages) return implode(' ',$messages);
    }
    return match ($error->httpStatus) {
        400=>$error->validationBody===null && $error->kind==='credentials'
            ? 'Не удалось проверить подключение Диадока. Попросите администратора проверить подключение в ЛК.'
            : 'Диадок отклонил данные и не указал конкретное поле. Передайте администратору номер рейса и время ошибки.',
        422=>'Диадок отклонил данные и не указал конкретное поле. Передайте администратору номер рейса и время ошибки.',
        401=>'Диадок не подтвердил вход. Попросите администратора проверить подключение Диадока в ЛК.',
        402=>'Диадок не подтвердил действующую подписку на API для ящика. Проверьте подписку организации.',
        403=>'Диадок запретил действие. Проверьте права сотрудника в ящике Диадока.',
        404=>'Диадок не нашёл запрошенный документ или ящик. Сверьте сведения в Диадоке.',
        409=>'Диадок сообщил о конфликте. Откройте актуальную версию ЭЗЗ и проверьте её статус перед повтором.',
        429=>'Диадок временно ограничил число запросов. Повторите позже.',
        500,502,503,504=>'Диадок временно не смог обработать запрос. Проверьте статус ЭЗЗ перед повтором.',
        default=>$error->getMessage(),
    };
}
