CREATE TRIGGER cascade_equipment_removal AFTER DELETE ON equipment
BEGIN
	DELETE FROM userfield_values
	WHERE object_id = OLD.id
		AND field_id IN (SELECT id FROM userfields WHERE entity = 'equipment');
END;
