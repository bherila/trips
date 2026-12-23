CREATE TABLE people (id TEXT PRIMARY KEY, name TEXT NOT NULL);
CREATE TABLE merged (id TEXT PRIMARY KEY, title TEXT NOT NULL, starts_on TEXT NOT NULL, ends_on TEXT NOT NULL);
CREATE TABLE trips (id TEXT PRIMARY KEY, title TEXT NOT NULL, owner_id TEXT NOT NULL REFERENCES people(id), merged_id TEXT REFERENCES merged(id));
CREATE INDEX trips_merged ON trips(merged_id);
CREATE TABLE plans (id TEXT PRIMARY KEY, trip_id TEXT REFERENCES trips(id), merged_id TEXT NOT NULL REFERENCES merged(id), kind TEXT NOT NULL, title TEXT NOT NULL,
  starts_at TEXT NOT NULL, ends_at TEXT, start_zone TEXT, end_zone TEXT, place TEXT, confirmation TEXT, price REAL);
CREATE INDEX plans_merged ON plans(merged_id, starts_at);
CREATE TABLE plan_people (plan_id TEXT NOT NULL REFERENCES plans(id), person_id TEXT NOT NULL REFERENCES people(id), PRIMARY KEY (plan_id, person_id));
CREATE TABLE comments (id TEXT PRIMARY KEY, merged_id TEXT NOT NULL REFERENCES merged(id), author_id TEXT NOT NULL REFERENCES people(id), body TEXT NOT NULL, at TEXT NOT NULL);
CREATE INDEX comments_merged ON comments(merged_id, at);
-- Shape of each delivery only: no addresses, subjects or bodies.
CREATE TABLE inbound (id INTEGER PRIMARY KEY, received_at TEXT NOT NULL, items INTEGER NOT NULL, bytes INTEGER NOT NULL, shape TEXT NOT NULL);
