-- A client's own note for in-person interview letters and the reminder on the day (Benjamin, 22 Dec 2026).
ALTER TABLE clients ADD COLUMN IF NOT EXISTS interview_note TEXT NULL AFTER maps_url;

-- HINE: one round; ask for Rajakumari at the gate; documents; own transport on the day (his words, 22 Dec 2026).
UPDATE clients SET interview_note = 'About the interview day\n- There is one round of interview.\n- Please report at the factory gate. Tell the security that you have come for an interview, and ask for Rajakumari, General Manager - HR.\n- Please bring two printed copies of your CV, your original degree or diploma certificate and mark sheets with a photocopy of each, and a photo ID such as Aadhaar.\n- Public transport to the plant is limited, so please make your own arrangement for the interview day, such as your own vehicle, an auto or Rapido. Company transport is provided on regular working days once you join.\n- If you cannot find the place, message us on WhatsApp at 81228 12340.'
 WHERE id = 5 AND name LIKE 'HINE%' AND (interview_note IS NULL OR interview_note = '');
