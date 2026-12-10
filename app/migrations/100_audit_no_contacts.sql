-- Eshcol Recruit, 10 Dec 2026 (plan 4.2): the audit trail keeps no readable contact details. From now on an old email or
-- mobile is kept only as a one-way code, and a failed sign-in keeps no typed email. This clears the ones already there.
-- Statements are separated by a line with ;;

UPDATE audit_log SET detail = JSON_REMOVE(detail, '$.old_email', '$.old_phone')
WHERE action = 'contact_change_accepted' AND detail IS NOT NULL AND JSON_VALID(detail)
  AND (JSON_CONTAINS_PATH(detail, 'one', '$.old_email', '$.old_phone'))
;;
UPDATE audit_log SET detail = JSON_REMOVE(detail, '$.email')
WHERE action = 'login_failed' AND detail IS NOT NULL AND JSON_VALID(detail) AND JSON_CONTAINS_PATH(detail, 'one', '$.email')
