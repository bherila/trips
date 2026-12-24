#!/usr/bin/env python3
"""Writes resources/js/trips/airports.json: each time zone and the codes of its airports, run together.

The data comes from airportsdata (https://github.com/mborsetti/airportsdata, MIT). To refresh it:

    pip download --no-deps airportsdata && unzip airportsdata-*.whl 'airportsdata/airports.csv'
    python3 scripts/airports/build.py airportsdata/airports.csv
"""

import csv
import json
import pathlib
import sys

zones: dict[str, set[str]] = {}
with open(sys.argv[1], encoding='utf-8') as file:
    for airport in csv.DictReader(file):
        code, zone = airport['iata'].upper(), airport['tz']
        if len(code) == 3 and code.isascii() and code.isalpha() and zone:
            zones.setdefault(zone, set()).add(code)

target = pathlib.Path(__file__).parents[2] / 'resources/js/trips/airports.json'
target.write_text(json.dumps({zone: ''.join(sorted(codes)) for zone, codes in sorted(zones.items())}, indent=2) + '\n', encoding='utf-8')
