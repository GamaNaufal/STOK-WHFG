"""Build the local address suggestions from the inputs listed in SOURCES.md."""

import argparse
import csv
import json
import re
from collections import defaultdict
from pathlib import Path


FIELD_NAMES = {
    'A': ('line_1', 'Alamat utama'), 'S': ('region', 'Provinsi atau wilayah'),
    'C': ('city', 'Kota atau lokalitas'), 'D': ('district', 'Distrik atau kecamatan'),
    'Z': ('postal_code', 'Kode pos'), 'X': ('sorting_code', 'Kode sortir pos'),
}
REGION_NAMES = {
    'area': 'Area', 'county': 'County', 'department': 'Departemen', 'district': 'Distrik',
    'emirate': 'Emirat', 'island': 'Pulau', 'parish': 'Parish', 'prefecture': 'Prefektur',
    'province': 'Provinsi', 'state': 'Negara bagian',
}
CITY_NAMES = {'district': 'Distrik', 'post_town': 'Kota pos', 'suburb': 'Suburb'}


def read_csv(file):
    with file.open(encoding='utf-8-sig', newline='') as stream:
        return list(csv.DictReader(stream))


def address_rules(file):
    string = r'"(?:[^"\\]|\\.)*"'
    pattern = rf'map\.put\(\s*"([A-Z]{{2}})",\s*((?:{string}\s*(?:\+\s*)?)+)\);'
    return {
        code: json.loads(''.join(json.loads(value) for value in re.findall(string, parts)))
        for code, parts in re.findall(pattern, file.read_text(encoding='utf-8'))
    }


def country_fields(rule, fallback, code):
    format_string = rule.get('fmt', fallback['fmt'])
    required = rule.get('require', fallback['require'])
    labels = {
        'S': REGION_NAMES.get(rule.get('state_name_type')), 'C': CITY_NAMES.get(rule.get('locality_name_type')),
        'Z': 'ZIP code' if rule.get('zip_name_type') == 'zip' else None,
    }
    if code == 'ID':
        format_string += '%D'
        required += 'C'
        labels.update(C='Kabupaten atau kota', D='Kecamatan')
    if code == 'JP':
        format_string += '%C'

    fields = {'line_1': {'label': FIELD_NAMES['A'][1], 'required': True},
              'line_2': {'label': 'Detail gedung atau unit', 'required': False}}
    for token, (name, label) in FIELD_NAMES.items():
        if token != 'A' and ('%' + token in format_string or token in required):
            fields[name] = {'label': labels.get(token) or label, 'required': token in required}
    return fields


def international_places(file, codes):
    places = defaultdict(lambda: defaultdict(dict))
    for row in read_csv(file):
        code = codes[row['country'].casefold()]
        if code != 'ID':
            region = '' if row['subcountry'] == 'N/A' else row['subcountry']
            places[code][region][row['name']] = []
    return places


def indonesia_places(file):
    # Extract provinces, cities/regencies and districts from the data dump.
    names = dict(re.findall(r"\('([0-9]{2}(?:\.[0-9]{2}){0,2})'\s*,\s*'((?:[^']|'')*)'\)",
                            file.read_text(encoding='utf-8-sig')))
    places = {name: {} for code, name in names.items() if '.' not in code}
    for code, name in sorted(names.items()):
        path = code.split('.')
        if len(path) == 2:
            places[names[path[0]]][name] = []
        elif len(path) == 3:
            places[names[path[0]]][names['.'.join(path[:2])]].append(name.replace("''", "'"))
    if len(places) != 38 or sum(len(cities) for cities in places.values()) != 514:
        raise ValueError('Periksa kelengkapan provinsi dan kabupaten/kota Indonesia.')
    for cities in places.values():
        for districts in cities.values():
            districts.sort(key=str.casefold)
    return places


def write_catalog(file, values):
    with file.open('w', encoding='utf-8', newline='\n') as stream:
        stream.write('{\n')
        stream.write(',\n'.join(
            '  ' + json.dumps(key, ensure_ascii=False) + ': ' + json.dumps(value, ensure_ascii=False, sort_keys=True)
            for key, value in values.items()
        ))
        stream.write('\n}\n')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('source', type=Path)
    parser.add_argument('--output', type=Path, default=Path('resources/data/export-address'))
    args = parser.parse_args()
    iso = read_csv(args.source / 'iso-countries.csv') + [{'Name': 'Kosovo', 'Code': 'XK'}]
    codes = {row['Name'].casefold(): row['Code'] for row in iso}
    localized = json.loads((args.source / 'territories-id.json').read_text(encoding='utf-8'))
    names = localized['main']['id']['localeDisplayNames']['territories']
    rules = address_rules(args.source / 'address-rules.java')
    countries = {}
    for row in iso:
        code = row['Code']
        countries[code] = {'code': code, 'name': names[code],
                           'fields': country_fields(rules.get(code, {}), rules['ZZ'], code)}
    countries = dict(sorted(countries.items(), key=lambda item: item[1]['name'].casefold()))
    places = international_places(args.source / 'world-cities.csv', codes)
    indonesia = indonesia_places(args.source / 'wilayah.sql')

    args.output.mkdir(parents=True, exist_ok=True)
    write_catalog(args.output / 'countries.json', countries)
    write_catalog(args.output / 'places.json', dict(sorted(places.items())))
    write_catalog(args.output / 'indonesia.json', dict(sorted(indonesia.items())))


if __name__ == '__main__':
    main()
