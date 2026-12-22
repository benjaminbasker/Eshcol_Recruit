-- Benjamin, 22 Dec 2026: HINE's shift is 8:30 am to 5:50 pm (the job descriptions and the facts read from them said 6:00 pm).
UPDATE roles SET jd_text = REPLACE(jd_text, '8:30 am to 6:00 pm', '8:30 am to 5:50 pm')
 WHERE id IN (269, 270) AND title LIKE 'Trainee Technicians%';
UPDATE fact_items SET body = REPLACE(body, '8:30 am to 6:00 pm', '8:30 am to 5:50 pm')
 WHERE (scope = 'role' AND scope_id IN (269, 270)) OR (scope = 'client' AND scope_id = 5);
