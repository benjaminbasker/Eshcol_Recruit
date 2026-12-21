-- Benjamin, 21 Dec 2026: freshers = B.E. / B.Tech up to 2 years or Diploma up to 3 years;
-- experienced = B.E. / B.Tech 2 years or more or Diploma 5 years or more. HIN-0269 still said "Diploma 3 to 5 years".
UPDATE roles SET jd_text = REPLACE(jd_text, 'B.E. / B.Tech freshers or up to 2 years; Diploma 3 to 5 years.', 'B.E. / B.Tech freshers or up to 2 years; Diploma up to 3 years.')
 WHERE id = 269 AND title LIKE 'Trainee Technicians%';
