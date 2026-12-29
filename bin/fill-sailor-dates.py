#!/usr/bin/env python3

import argparse
import csv
import json
import re
import sys
import time
import urllib.parse
import urllib.request
import urllib.error


CSV_PATH = "data/sailors.csv"
USER_AGENT = "505-results/1.0 (sailor data maintenance)"


def read_csv(path):
	with open(path, "r", encoding="utf-8", newline="") as handle:
		reader = csv.reader(handle)
		rows = list(reader)
	return rows


def write_csv(path, rows):
	with open(path, "w", encoding="utf-8", newline="") as handle:
		writer = csv.writer(handle, lineterminator="\n")
		writer.writerows(rows)


def get_json(url, data=None):
	for attempt in range(5):
		request = urllib.request.Request(
			url,
			data=data,
			headers={
				"User-Agent": USER_AGENT,
				"Accept": "application/json",
				"Content-Type": "application/x-www-form-urlencoded",
			},
		)
		try:
			with urllib.request.urlopen(request, timeout=60) as response:
				return json.load(response)
		except urllib.error.HTTPError as error:
			if error.code != 429 or attempt == 4:
				raise
			time.sleep(5 * (attempt + 1))


def normalize_date(value):
	value = value.strip()
	if not value:
		return ""

	match = re.match(r"^(\d{4})-(\d{2})-(\d{2})$", value)
	if match:
		year, month, day = match.groups()
		if 1 <= int(month) <= 12 and 1 <= int(day) <= 31:
			return f"{year}-{month}-{day}"

	match = re.match(r"^(\d{4})$", value)
	if match:
		return match.group(1)

	match = re.match(r"^(\d{1,2})[/-](\d{1,2})[/-](\d{4})$", value)
	if match:
		day, month, year = match.groups()
		if 1 <= int(month) <= 12 and 1 <= int(day) <= 31:
			return f"{year}-{month.zfill(2)}-{day.zfill(2)}"

	match = re.match(r"^(\d{1,2}) ([A-Za-z]+) (\d{4})$", value)
	if match:
		day, month_name, year = match.groups()
		months = {
			"January": "01",
			"February": "02",
			"March": "03",
			"April": "04",
			"May": "05",
			"June": "06",
			"July": "07",
			"August": "08",
			"September": "09",
			"October": "10",
			"November": "11",
			"December": "12",
		}
		month = months.get(month_name)
		if month:
			return f"{year}-{month}-{day.zfill(2)}"

	return ""


def wikidata_date(value):
	match = re.match(r"^(\d{4})(?:-(\d{2})(?:-(\d{2}))?)?", value)
	if not match:
		return ""
	year, month, day = match.groups()
	if month and day:
		return f"{year}-{month}-{day}"
	if month:
		return f"{year}-{month}"
	return year


def plausible_date(value, field):
	year = int(value[:4])
	return year >= (1900 if field == "birth" else 1956)


def parse_wikipedia_dates(wikitext):
	birth = ""
	death = ""

	for field, pattern in (
		("birth", r"(?im)^\s*\|\s*birth_date\s*=\s*(.+?)\s*$"),
		("death", r"(?im)^\s*\|\s*death_date\s*=\s*(.+?)\s*$"),
	):
		match = re.search(pattern, wikitext)
		if not match:
			continue
		value = re.sub(r"<[^>]+>", " ", match.group(1))
		value = value.strip()

		template = re.search(
			r"\{\{\s*(?:birth|death)(?:-date| date)?(?: and age)?"
			r"\|(\d{4})\|(\d{1,2})\|(\d{1,2})",
			value,
			re.IGNORECASE,
		)
		if template:
			year, month, day = template.groups()
			parsed = f"{year}-{month.zfill(2)}-{day.zfill(2)}"
		else:
			template = re.search(
				r"\{\{[^|]+\|(\d{1,2} [A-Za-z]+ \d{4})",
				value,
				re.IGNORECASE,
			)
			if template:
				parsed = normalize_date(template.group(1))
			else:
				parsed = normalize_date(re.sub(r"\{\{[^}]*\}\}", " ", value).strip())

		if field == "birth":
			birth = parsed
		else:
			death = parsed

	if not birth:
		match = re.search(r"(?i)\[\[Category:(\d{4}) births\]\]", wikitext)
		if match:
			birth = match.group(1)

	if not death:
		match = re.search(r"(?i)\[\[Category:(\d{4}) deaths\]\]", wikitext)
		if match:
			death = match.group(1)

	return birth, death


def fill_wikipedia(rows, header, stats):
	name_index = header.index("Name")
	wikipedia_index = header.index("Wikipedia")
	birth_index = header.index("Birth Date")
	death_index = header.index("Death Date")
	titles = []
	row_by_title = {}

	for row_index, row in enumerate(rows[1:], start=1):
		if len(row) <= wikipedia_index:
			continue
		url = row[wikipedia_index].strip()
		match = re.match(r"https://en\.wikipedia\.org/wiki/(.+)$", url)
		if not match:
			continue
		title = urllib.parse.unquote(match.group(1)).replace("_", " ")
		titles.append(title)
		row_by_title.setdefault(title, []).append(row_index)

	for offset in range(0, len(titles), 50):
		batch = titles[offset : offset + 50]
		params = urllib.parse.urlencode(
			{
				"action": "query",
				"prop": "revisions",
				"rvprop": "content",
				"rvslots": "main",
				"titles": "|".join(batch),
				"format": "json",
				"formatversion": "2",
			}
		)
		data = get_json("https://en.wikipedia.org/w/api.php?" + params)
		for page in data["query"]["pages"]:
			title = page.get("title")
			revisions = page.get("revisions")
			if not title or not revisions:
				continue
			wikitext = revisions[0]["slots"]["main"]["content"]
			birth, death = parse_wikipedia_dates(wikitext)
			for row_index in row_by_title.get(title, []):
				row = rows[row_index]
				name = row[name_index] if len(row) > name_index else ""
				if (
					birth
					and plausible_date(birth, "birth")
					and len(row) > birth_index
					and not row[birth_index].strip()
				):
					row[birth_index] = birth
					stats["wikipedia_birth"] += 1
					print(f"birth\tWikipedia\t{name}\t{birth}")
				if (
					death
					and plausible_date(death, "death")
					and len(row) > death_index
					and not row[death_index].strip()
				):
					row[death_index] = death
					stats["wikipedia_death"] += 1
					print(f"death\tWikipedia\t{name}\t{death}")
		time.sleep(0.2)


def fill_wikidata(rows, header, stats):
	name_index = header.index("Name")
	birth_index = header.index("Birth Date")
	death_index = header.index("Death Date")

	names = []
	for row in rows[1:]:
		if len(row) <= name_index:
			continue
		name = row[name_index].strip()
		if name and name not in names:
			names.append(name)

	occupation_words = (
		"sailor",
		"skipper",
		"yacht racer",
		"yachtsman",
		"yachtswoman",
		"racing sailor",
	)

	for offset in range(0, len(names), 150):
		batch = names[offset : offset + 150]
		values = " ".join(
			json.dumps(name, ensure_ascii=False) + "@en"
			for name in batch
		)
		query = f"""
SELECT ?person ?label ?birth ?death ?occupationLabel WHERE {{
  VALUES ?label {{ {values} }}
  ?person rdfs:label ?label.
  FILTER(LANG(?label) = "en")
  OPTIONAL {{ ?person wdt:P569 ?birth }}
  OPTIONAL {{ ?person wdt:P570 ?death }}
  OPTIONAL {{ ?person wdt:P106 ?occupation }}
  SERVICE wikibase:label {{
    bd:serviceParam wikibase:language "en".
  }}
}}
"""
		data = get_json(
			"https://query.wikidata.org/sparql",
			urllib.parse.urlencode(
				{"query": query, "format": "json"}
			).encode("utf-8"),
		)

		candidates = {}
		for item in data["results"]["bindings"]:
			label = item["label"]["value"]
			occupation = item.get("occupationLabel", {}).get("value", "").lower()
			person = item["person"]["value"]
			birth = wikidata_date(item["birth"]["value"]) if "birth" in item else ""
			death = wikidata_date(item["death"]["value"]) if "death" in item else ""
			if not (birth or death):
				continue
			if not any(word in occupation for word in occupation_words):
				continue
			candidates.setdefault(label, set()).add((person, birth, death))

		for name, matches in candidates.items():
			person_matches = {}
			for person, birth, death in matches:
				person_matches[person] = (birth, death)
			if len(person_matches) != 1:
				continue
			birth, death = next(iter(person_matches.values()))
			for row in rows[1:]:
				if len(row) <= name_index:
					continue
				if row[name_index].strip() != name:
					continue
				if birth and plausible_date(birth, "birth") and not row[birth_index].strip():
					row[birth_index] = birth
					stats["wikidata_birth"] += 1
					print(f"birth\tWikidata\t{name}\t{birth}")
				if death and plausible_date(death, "death") and not row[death_index].strip():
					row[death_index] = death
					stats["wikidata_death"] += 1
					print(f"death\tWikidata\t{name}\t{death}")
		time.sleep(0.5)


def main():
	parser = argparse.ArgumentParser(
		description="Fill missing sailor birth and death dates from public biography sources."
	)
	parser.add_argument(
		"--source",
		choices=("all", "wikipedia", "wikidata"),
		default="all",
	)
	parser.add_argument(
		"--dry-run",
		action="store_true",
		help="Fetch and report matches without writing data/sailors.csv.",
	)
	args = parser.parse_args()

	rows = read_csv(CSV_PATH)
	header = rows[0]
	birth_index = header.index("Birth Date")
	death_index = header.index("Death Date")
	for row in rows[1:]:
		for index in (birth_index, death_index):
			if len(row) > index and row[index].strip():
				normalized = normalize_date(row[index])
				if normalized:
					row[index] = normalized
	stats = {
		"wikipedia_birth": 0,
		"wikipedia_death": 0,
		"wikidata_birth": 0,
		"wikidata_death": 0,
	}

	if args.source in ("all", "wikipedia"):
		fill_wikipedia(rows, header, stats)
	if args.source in ("all", "wikidata"):
		fill_wikidata(rows, header, stats)

	if not args.dry_run:
		write_csv(CSV_PATH, rows)

	print("summary", json.dumps(stats, sort_keys=True))


if __name__ == "__main__":
	main()
