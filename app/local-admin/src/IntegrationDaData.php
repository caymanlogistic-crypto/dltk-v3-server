<?php
declare(strict_types=1);

require_once __DIR__.'/IntegrationClients.php';

const INTEGRATION_DADATA_API='https://suggestions.dadata.ru/suggestions/api/4_1/rs';

function integration_dadata_suggestions(string $apiKey, string $method, array $query, ?callable $transport): array {
    if (!in_array($method,['findById/party','suggest/address'],true)) throw new LogicException('Unsupported DaData operation.');
    if (!integration_key_valid($apiKey)) throw new IntegrationServiceError('credentials','Проверьте API-ключ DaData.');
    $transport??='integration_http_json';
    $payload=$transport('DaData',INTEGRATION_DADATA_API.'/'.$method,$query,
        ['Authorization: Token '.$apiKey]);
    $suggestions=$payload['suggestions']??null;
    if (!is_array($suggestions) || !array_is_list($suggestions)) {
        throw new IntegrationServiceError('response','DaData не вернула список результатов.',200);
    }
    return $suggestions;
}

function integration_dadata_find_company(string $apiKey, string $inn, ?string $kpp=null, ?callable $transport=null): array {
    if (!preg_match('/^(?:[0-9]{10}|[0-9]{12})$/D',$inn)
        || ($kpp!==null && !preg_match('/^[0-9]{9}$/D',$kpp))) {
        throw new IntegrationServiceError('input','Проверьте формат ИНН и КПП.');
    }
    $query=['query'=>$inn]+($kpp===null ? [] : ['kpp'=>$kpp]);
    $companies=[];
    foreach (integration_dadata_suggestions($apiKey,'findById/party',$query,$transport) as $entry) {
        $data=$entry['data']??null;
        if (!is_array($data) || ($data['inn']??null)!==$inn || ($kpp!==null && ($data['kpp']??null)!==$kpp)) continue;
        $companies[]=[
            'name'=>$entry['value']??null,
            'inn'=>$data['inn'],
            'kpp'=>$data['kpp']??null,
            'ogrn'=>$data['ogrn']??null,
            'status'=>$data['state']['status']??null,
            'branch_type'=>$data['branch_type']??null,
            'address'=>$data['address']['unrestricted_value']??null,
        ];
    }
    return $companies;
}

function integration_dadata_suggest_addresses(string $apiKey, string $address, int $count=5, ?callable $transport=null): array {
    if (trim($address)==='' || mb_strlen($address,'UTF-8')>300 || $count<1 || $count>20) {
        throw new IntegrationServiceError('input','Проверьте адрес и количество подсказок.');
    }
    $addresses=[];
    foreach (integration_dadata_suggestions($apiKey,'suggest/address',['query'=>$address,'count'=>$count],$transport) as $entry) {
        $formatted=$entry['unrestricted_value']??null;
        $data=$entry['data']??null;
        if (!is_string($formatted) || $formatted==='' || !is_array($data)) {
            throw new IntegrationServiceError('response','DaData вернула неожиданный формат адреса.');
        }
        $result=['address'=>$formatted];
        foreach ([
            'postal_code'=>'postal_code','country'=>'country','region'=>'region_with_type','city'=>'city_with_type',
            'city_district'=>'city_district_with_type','settlement'=>'settlement_with_type','street'=>'street_with_type',
            'house'=>'house','block'=>'block','flat'=>'flat','fias_id'=>'fias_id','fias_level'=>'fias_level',
            'latitude'=>'geo_lat','longitude'=>'geo_lon',
        ] as $key=>$field) {
            $result[$key]=$data[$field]??null;
        }
        $addresses[]=$result;
    }
    return $addresses;
}
