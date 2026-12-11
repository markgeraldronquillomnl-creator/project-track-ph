-- Adds a place name and map coordinates to each project, so the public page can show a map pin.
ALTER TABLE projects ADD COLUMN IF NOT EXISTS location TEXT NULL AFTER municipality;
ALTER TABLE projects ADD COLUMN IF NOT EXISTS latitude DECIMAL(9,6) NULL AFTER location;
ALTER TABLE projects ADD COLUMN IF NOT EXISTS longitude DECIMAL(9,6) NULL AFTER latitude;
