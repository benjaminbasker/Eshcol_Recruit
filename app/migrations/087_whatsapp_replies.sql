-- Eshcol Recruit (30 Nov 2026): WhatsApp replies act on their own. A candidate's WhatsApp (typed or a button) is kept
-- in their conversation like an email, so it shows on My day and Messages; "Yes, I will attend" marks the interview as
-- confirmed by the candidate; "remove me" gets their own Remove my details link straight back (never deleted from the
-- message itself: numbers can be shared).
-- Statements are separated by a line with ;;

ALTER TABLE candidate_messages MODIFY COLUMN source ENUM('email','form','whatsapp') NOT NULL DEFAULT 'email';
;;
ALTER TABLE interviews ADD COLUMN candidate_confirmed_at DATETIME NULL AFTER reminded_at;
;;
ALTER TABLE whatsapp_inbox ADD COLUMN handled VARCHAR(40) NULL AFTER payload;
;;
