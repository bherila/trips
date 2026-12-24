#!/usr/bin/env python3
"""Writes two lists to resources/js/trips:

- airports.json: each time zone and the codes of its airports, run together.
- airport-names.json: "code|city|name|country" for each airport, to look one up.

The data comes from airportsdata (https://github.com/mborsetti/airportsdata, MIT). To refresh it:

    pip download --no-deps airportsdata && unzip airportsdata-*.whl 'airportsdata/airports.csv'
    python3 scripts/airports/build.py airportsdata/airports.csv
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

target = pathlib.Path(__file__).parents[2] / 'resources/js/trips'
for file_name, data in {
    'airports.json': {zone: ''.join(sorted(codes)) for zone, codes in sorted(zones.items())},
    'airport-names.json': [names[code] for code in sorted(names)],
}.items():
    (target / file_name).write_text(json.dumps(data, indent=2, ensure_ascii=False) + '\n', encoding='utf-8')
