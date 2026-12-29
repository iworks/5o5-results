#!/usr/bin/env python3

import argparse
import csv
import glob
import json
import re
import sys
import time
import urllib.parse
import urllib.request
import urllib.error


CSV_PATH = "data/sailors.csv"
USER_AGENT = "505-results/1.0 (sailor data maintenance)"
WIKIDATA_ENDPOINT = "https://query.wikidata.org/sparql"
WIKIDATA_API = "https://www.wikidata.org/w/api.php"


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


def entity_claim_values(entity, property_id):
	values = []
	for statement in entity.get("claims", {}).get(property_id, []):
		if statement.get("rank") == "deprecated":
			continue
		snak = statement.get("mainsnak", {})
		if snak.get("snaktype") != "value":
			continue
		value = snak.get("datavalue", {}).get("value")
		if value is not None:
			values.append(value)
	return values


def single_text_claim(entity, property_id):
	values = entity_claim_values(entity, property_id)
	texts = {
		value["text"].strip()
		for value in values
		if isinstance(value, dict) and value.get("text", "").strip()
	}
	return next(iter(texts)) if len(texts) == 1 else ""


def single_external_id(entity, property_id):
	values = entity_claim_values(entity, property_id)
	texts = {str(value).strip() for value in values if str(value).strip()}
	return next(iter(texts)) if len(texts) == 1 else ""


def height_in_centimeters(entity):
	values = entity_claim_values(entity, "P2048")
	heights = set()
	for value in values:
		if not isinstance(value, dict):
			continue
		try:
			amount = float(value["amount"].lstrip("+"))
		except (KeyError, ValueError):
			continue
		unit = value.get("unit", "").rsplit("/", 1)[-1]
		if unit == "Q11573":
			amount *= 100
		elif unit != "Q174728":
			continue
		if 100 <= amount <= 230:
			heights.add(str(round(amount)))
	return next(iter(heights)) if len(heights) == 1 else ""


def wikidata_profile(entity):
	profile = {}
	full_name = single_text_claim(entity, "P1477")
	if full_name:
		profile["Full Name"] = full_name

	height = height_in_centimeters(entity)
	if height:
		profile["Height"] = height

	description = entity.get("descriptions", {}).get("en", {}).get("value", "").strip()
	if description:
		profile["Description"] = description

	sitelink = entity.get("sitelinks", {}).get("enwiki", {}).get("title", "")
	if sitelink:
		profile["Wikipedia"] = (
			"https://en.wikipedia.org/wiki/"
			+ urllib.parse.quote(sitelink.replace(" ", "_"), safe="()'")
		)

	olympedia_id = single_external_id(entity, "P4065")
	if olympedia_id.isdigit():
		profile["Olympedia"] = f"https://www.olympedia.org/athletes/{olympedia_id}"

	website = single_external_id(entity, "P856")
	if website.startswith(("https://", "http://")):
		profile["Website"] = website

	for column, property_id in (
		("Facebook", "P2013"),
		("Instagram", "P2003"),
		("Twitter", "P2002"),
		("LinkedIn", "P6634"),
	):
		value = single_external_id(entity, property_id)
		if value and not any(character.isspace() for character in value):
			profile[column] = value

	nickname = single_text_claim(entity, "P1449")
	if nickname:
		profile["Nickname"] = nickname

	return profile


def fill_profile_data(rows, header, stats):
	name_index = header.index("Name")
	nation_index = header.index("Nation")
	field_indexes = {
		field: header.index(field)
		for field in (
			"Club",
			"Description",
			"Website",
			"Facebook",
			"Full Name",
			"Height",
			"Wikipedia",
			"LinkedIn",
			"Instagram",
			"Twitter",
			"Nickname",
			"Olympedia",
		)
	}

	club_path = "data/clubs/clubs.csv"
	with open(club_path, "r", encoding="utf-8", newline="") as handle:
		club_rows = list(csv.DictReader(handle))
	club_names = {
		(row["Country"], row["Name"])
		for row in club_rows
		if row.get("Country") and row.get("Name")
	}
	club_id_to_row = {}
	targets = {}
	for row_index, row in enumerate(rows[1:], start=1):
		if len(row) <= name_index or len(row) <= nation_index:
			continue
		name = row[name_index].strip()
		nation = row[nation_index].strip()
		if not name or not nation:
			continue
		if not any(
			len(row) > index and not row[index].strip()
			for index in field_indexes.values()
		):
			continue
		targets.setdefault((nation, name), []).append(row_index)

	names = sorted({name for _, name in targets})
	country_aliases = {"RSA": "ZAF", "BER": "BMU"}
	stats["profile_candidates"] = 0
	stats["profile_ambiguous"] = 0
	stats["profile_filled"] = {field: 0 for field in field_indexes}

	for offset in range(0, len(names), 75):
		batch = names[offset : offset + 75]
		values = " ".join(
			json.dumps(name, ensure_ascii=False) + "@en"
			for name in batch
		)
		query = f"""
SELECT ?person ?label ?countryCode ?occupationLabel ?description WHERE {{
  VALUES ?label {{ {values} }}
  ?person rdfs:label ?label.
  ?person wdt:P106 ?occupation.
  ?occupation rdfs:label ?occupationLabel.
  FILTER(LANG(?occupationLabel) = "en")
  FILTER(REGEX(?occupationLabel, "sailor|skipper|yacht racer|yachtsman|yachtswoman", "i"))
  OPTIONAL {{ ?person wdt:P27/wdt:P298 ?countryCode }}
  OPTIONAL {{ ?person schema:description ?description.
    FILTER(LANG(?description) = "en")
  }}
}}
"""
		data = get_json(
			WIKIDATA_ENDPOINT,
			urllib.parse.urlencode({"query": query, "format": "json"}).encode("utf-8"),
		)
		candidates = {}
		for item in data["results"]["bindings"]:
			label = item["label"]["value"]
			qid = item["person"]["value"].rsplit("/", 1)[-1]
			candidate = candidates.setdefault(
				(label, qid),
				{"countries": set(), "sailing_occupation": False},
			)
			if "countryCode" in item:
				candidate["countries"].add(item["countryCode"]["value"])
			occupation = item.get("occupationLabel", {}).get("value", "").lower()
			if any(
				word in occupation
				for word in ("sailor", "skipper", "yacht racer", "yachtsman", "yachtswoman")
			):
				candidate["sailing_occupation"] = True

		qualified = {}
		for (label, qid), candidate in candidates.items():
			if not candidate["sailing_occupation"]:
				continue
			for nation, name in targets:
				expected_country = country_aliases.get(nation, nation)
				if name == label and expected_country in candidate["countries"]:
					qualified.setdefault((nation, name), set()).add(qid)

		entity_ids = sorted({qid for qids in qualified.values() for qid in qids})
		if not entity_ids:
			time.sleep(0.5)
			continue
		unique_entities = {}
		for entity_offset in range(0, len(entity_ids), 50):
			params = urllib.parse.urlencode(
				{
					"action": "wbgetentities",
					"ids": "|".join(entity_ids[entity_offset : entity_offset + 50]),
					"props": "claims|descriptions|sitelinks",
					"languages": "en",
					"format": "json",
				}
			)
			entity_data = get_json(f"{WIKIDATA_API}?{params}")
			unique_entities.update(entity_data.get("entities", {}))

		club_ids = set()
		for qid in entity_ids:
			for value in entity_claim_values(unique_entities.get(qid, {}), "P463"):
				if isinstance(value, dict) and value.get("id"):
					club_ids.add(value["id"])
		club_labels = {}
		for club_offset in range(0, len(club_ids), 50):
			params = urllib.parse.urlencode(
				{
					"action": "wbgetentities",
					"ids": "|".join(sorted(club_ids)[club_offset : club_offset + 50]),
					"props": "labels",
					"languages": "all",
					"format": "json",
				}
			)
			club_data = get_json(f"{WIKIDATA_API}?{params}")
			for qid, entity in club_data.get("entities", {}).items():
				labels = {
					item.get("value", "").strip()
					for item in entity.get("labels", {}).values()
					if item.get("value", "").strip()
				}
				club_labels[qid] = labels

		for key, qids in qualified.items():
			if len(qids) != 1:
				stats["profile_ambiguous"] += 1
				continue
			qid = next(iter(qids))
			entity = unique_entities.get(qid)
			if not entity:
				continue
			profile = wikidata_profile(entity)
			canonical_clubs = set()
			for value in entity_claim_values(entity, "P463"):
				if not isinstance(value, dict):
					continue
				for label in club_labels.get(value.get("id"), set()):
					candidate = (key[0], label)
					if candidate in club_names:
						canonical_clubs.add(label)
			if len(canonical_clubs) == 1:
				profile["Club"] = next(iter(canonical_clubs))
			for row_index in targets[key]:
				row = rows[row_index]
				for field, value in profile.items():
					index = field_indexes[field]
					if not row[index].strip():
						row[index] = value
						stats["profile_filled"][field] += 1
						print(f"{field}\tWikidata\t{row[name_index]}\t{value}")
				stats["profile_candidates"] += 1
		time.sleep(0.5)


def fill_clubs_from_results(rows, header, stats):
	name_index = header.index("Name")
	club_index = header.index("Club")
	sailors_by_name = {}
	for row_index, row in enumerate(rows[1:], start=1):
		if len(row) <= name_index or not row[name_index].strip():
			continue
		sailors_by_name.setdefault(row[name_index].strip(), []).append(row_index)

	with open("data/clubs/clubs.csv", "r", encoding="utf-8", newline="") as handle:
		canonical_clubs = {
			club["Name"].strip()
			for club in csv.DictReader(handle)
			if club.get("Name", "").strip()
		}

	evidence = {}
	for path in glob.glob("data/results/**/*.csv", recursive=True):
		if path.endswith(".gear.csv") or path.endswith("_blank.csv"):
			continue
		try:
			with open(path, "r", encoding="utf-8-sig", newline="") as handle:
				reader = csv.DictReader(handle)
				fieldnames = reader.fieldnames or []
				results = list(reader)
		except UnicodeDecodeError:
			with open(path, "r", encoding="cp1252", newline="") as handle:
				reader = csv.DictReader(handle)
				fieldnames = reader.fieldnames or []
				results = list(reader)
		fields = {
			field.strip().casefold(): field
			for field in fieldnames
			if field
		}
		person_columns = [
			fields[field]
			for field in ("helm", "crew", "skipper")
			if field in fields
		]
		club_column = fields.get("club") or fields.get("yacht club")
		if not person_columns or not club_column:
			continue
		for result in results:
			club = (result.get(club_column) or "").strip()
			if club not in canonical_clubs:
				continue
			for column in person_columns:
				name = (result.get(column) or "").strip()
				if name in sailors_by_name:
					evidence.setdefault(name, {}).setdefault(club, set()).add(path)

	stats["clubs_filled"] = 0
	for name, clubs in evidence.items():
		row_indexes = sailors_by_name[name]
		if len(row_indexes) != 1 or len(clubs) != 1:
			continue
		club, result_files = next(iter(clubs.items()))
		if len(result_files) < 2:
			continue
		row = rows[row_indexes[0]]
		if row[club_index].strip():
			continue
		row[club_index] = club
		stats["clubs_filled"] += 1
		print(f"Club\tResults\t{name}\t{club}\t{len(result_files)} events")


def main():
	parser = argparse.ArgumentParser(
		description="Fill missing sailor data from public biography and result sources."
	)
	parser.add_argument(
		"--source",
		choices=("all", "wikipedia", "wikidata", "profile", "clubs"),
		default="all",
	)
	parser.add_argument(
		"--dry-run",
		action="store_true",
		help="Fetch and report matches without writing data/sailors.csv.",
	)
	parser.add_argument(
		"--profile-data",
		action="store_true",
		help="Also fill missing profile fields from unique, country-matched sailor records in Wikidata.",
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
	if args.source == "profile" or args.profile_data:
		fill_profile_data(rows, header, stats)
	if args.source == "clubs":
		fill_clubs_from_results(rows, header, stats)

	if not args.dry_run:
		write_csv(CSV_PATH, rows)

	print("summary", json.dumps(stats, sort_keys=True))


if __name__ == "__main__":
	main()
