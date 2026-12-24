#!/usr/bin/env python3
"""Writes two lists to resources/js/trips:

- airports.json: each time zone and the codes of its airports, run together.
- airport-names.json: "code|city|name|country" for each airport, to look one up, the large ones first.

The data comes from airportsdata (https://github.com/mborsetti/airportsdata, MIT), and how large an
airport is from OurAirports (https://ourairports.com/data/, public domain). To refresh it:

    pip download --no-deps airportsdata && unzip airportsdata-*.whl 'airportsdata/airports.csv'
    curl -o ourairports.csv https://davidmegginson.github.io/ourairports-data/airports.csv
    python3 scripts/airports/build.py airportsdata/airports.csv ourairports.csv
"""

import csv
import json
import pathlib
import sys

zones: dict[str, set[str]] = {}
names: dict[str, str] = {}
with open(sys.argv[1], encoding='utf-8') as file:
    for airport in csv.DictReader(file):
        code, zone = airport['iata'].upper(), airport['tz']
        if len(code) == 3 and code.isascii() and code.isalpha() and zone:
            zones.setdefault(zone, set()).add(code)
            names[code] = '|'.join([code, *(airport[key].replace('|', ' ').strip() for key in ('city', 'name', 'country'))])

order: dict[str, int] = {}
with open(sys.argv[2], encoding='utf-8') as file:
    for airport in csv.DictReader(file):
        flown = airport['scheduled_service'] == 'yes'
        size = ('large_airport', 'medium_airport').index(airport['type']) if flown and airport['type'] in ('large_airport', 'medium_airport') else 2 if flown else 3
        order[airport['iata_code']] = min(size, order.get(airport['iata_code'], 3))

target = pathlib.Path(__file__).parents[2] / 'resources/js/trips'
for file_name, data in {
    'airports.json': {zone: ''.join(sorted(codes)) for zone, codes in sorted(zones.items())},
    'airport-names.json': [names[code] for code in sorted(names, key=lambda code: (order.get(code, 3), code))],
}.items():
    (target / file_name).write_text(json.dumps(data, indent=2, ensure_ascii=False) + '\n', encoding='utf-8')
