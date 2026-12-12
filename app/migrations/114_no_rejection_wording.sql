-- 114 (12 Dec 2026): the trial showed Claude telling people they were "not taken forward". Benjamin: no candidate is
-- rejected by us; when a profile does not suit one client, we match it to the next suitable opening with another client.
-- Only the original sentence is replaced, so an entry he has already reworded in Settings › WhatsApp answers is left alone.
UPDATE kb_entries
   SET answer = REPLACE(answer,
       'Not taken forward: this position did not work out this time, but their CV stays with us for suitable openings.',
       'Profile did not suit this client: no candidate is rejected by us; when a profile does not suit one client, we match it to the next suitable opening with another client. Never use the words rejected or not taken forward.')
 WHERE section = 'candidate' AND title = 'Any update on my application?'
