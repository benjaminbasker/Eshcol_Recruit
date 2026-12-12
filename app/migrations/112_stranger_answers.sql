-- 12 Dec 2026, Benjamin: Stage 3 of the WhatsApp answers plan. Numbers not in Recruit: Claude places the sender (job seeker,
-- company or property owner, supplier or other) and answers job seekers from the Candidate FAQ and companies from the services
-- write-up below (taken from the keyword replies he approved on 4 Dec, v2). Company enquiries go on My day and by email to him.
INSERT INTO kb_entries (section, title, asked_as, answer, action, sort) VALUES
  ('services', 'Recruitment: finding people for a company', 'hire, hiring, recruit, recruitment, recruiter, headhunt, headhunting, candidates, profiles, resources, requirement, position, opening to fill', 'Thank you for considering Eshcol Global. We find people who fit the role, the team and the business, from freshers to senior roles, in Chennai and across India. We handle sourcing, screening and the offer, with a replacement guarantee.
More: https://www.eshcolglobal.com/recruitment-services/
To get started, please reply with:
• your company name and city
• the role(s) and how many people
• experience and budget, if known
• when you need them to join
Our Director, Benjamin Basker, will get back to you.', 'answer', 10),
  ('services', 'Contract and temporary staff (staffing)', 'staffing, contract, contract staff, temporary, temp, manpower, deputation, third party, third-party payroll, on our payroll', 'We provide contract and temporary staff, screened and in place fast. They work at your site on our payroll, with salary, PF, ESI, benefits and compliance handled by us.
More: https://www.eshcolglobal.com/staffing-services/
Please reply with your company name, the roles, how many people, the location and for how long. Our Director, Benjamin Basker, will get back to you.', 'answer', 20),
  ('services', 'Payroll and HR outsourcing', 'payroll, outsourcing, outsource, hr outsourcing, compliance, statutory, pf, esi, labour law', 'We can run your HR function for you: payroll, statutory compliance (PF, ESI and more), HR operations and hiring, with an NDA as standard.
More: https://www.eshcolglobal.com/hr-outsourcing/
Please reply with your company name and roughly how many employees you have. Our Director, Benjamin Basker, will get back to you.', 'answer', 30),
  ('services', 'HR consulting: policies, performance, salary structures', 'hr, consulting, consultant, policy, policies, handbook, appraisal, performance, kra, kpi, salary structure, compensation, organisation, org structure', 'We help companies set up and improve HR: policies, performance management, salary structures, engagement and organisation design, from first review to putting it in place.
More: https://www.eshcolglobal.com/hr-solutions/
Please tell us briefly what you need help with, and our Director, Benjamin Basker, will get back to you.', 'answer', 40),
  ('services', 'Training and workshops', 'training, workshop, coaching, leadership, soft skills, communication, development', 'We run customised training: leadership, management, communication and functional skills, through workshops and coaching.
More: https://www.eshcolglobal.com/training-development/
Please reply with the topic, the team size and the location. Our Director, Benjamin Basker, will get back to you.', 'answer', 50),
  ('services', 'Attrition and employee engagement', 'attrition, retention, engagement, employee survey, people leaving', 'We help reduce attrition: engagement surveys, manager effectiveness, recognition and work on who is at risk of leaving.
More: https://www.eshcolglobal.com/employee-engagement-retention/
Please tell us a little about your team and what you''re seeing, and our Director, Benjamin Basker, will get back to you.', 'answer', 60),
  ('services', 'Prices, quotes and proposals', 'price, pricing, quote, quotation, proposal, charges, rates, cost, commercials, terms', 'Every requirement is different, so we send a proposal once we understand what you need. Please reply with your company name, the service you''re looking for, and the details (roles, numbers, location or property). Our Director, Benjamin Basker, will send you a proposal.
Never quote a fee, rate or price on WhatsApp: the Director sends a proposal.', 'answer', 70),
  ('services', 'About Eshcol, brochure, all services', 'brochure, profile, company profile, services, about, about you, who are you', 'Here is our HR services brochure: https://www.eshcolglobal.com/downloads/Eshcol-HR-Services-Brochure.pdf
About us: https://www.eshcolglobal.com/about-our-company/
All our HR services: https://www.eshcolglobal.com/human-resources-services/
Property services: https://www.eshcolglobal.com/estate-management-services/', 'answer', 80),
  ('services', 'Property services (overview)', 'property, properties, estate, real estate, nri', 'We look after property in Chennai and across India. Reply with one word:
MANAGE: property management (tenants, rent, maintenance, NRI owners)
LEASE: renting out or renting a property
BUYSELL: buying or selling a property
More: https://www.eshcolglobal.com/estate-management-services/', 'answer', 90),
  ('services', 'Property management for owners', 'property management, manage, tenant, rent collection, maintenance, caretaker', 'We manage property for owners, including NRI owners: tenant screening, rent collection, inspections and maintenance.
More: https://www.eshcolglobal.com/property-management/
Please reply with the area, the type of property (flat, house, commercial) and what you need. We''ll get back to you.', 'answer', 100),
  ('services', 'Leasing: renting out or renting a property', 'lease, leasing, rent, rental, to let, to-let, tenant wanted, house for rent, office space', 'We handle leasing for owners and tenants, residential and commercial: marketing, tenant screening, negotiation and documentation.
More: https://www.eshcolglobal.com/leasing-property/
Please reply with the area, the type of property and your budget or expected rent. We''ll get back to you.', 'answer', 110),
  ('services', 'Buying or selling a property', 'buysell, buy, sell, sale, selling, buying, purchase, plot, land, flat for sale, investment', 'We guide buyers and sellers from start to registration: market analysis, inspections, negotiation and paperwork.
More: https://www.eshcolglobal.com/buying-selling-property/
Please reply with whether you''re buying or selling, the area, the type of property and your budget or price. We''ll get back to you.', 'answer', 120),
  ('services', 'Contacting Eshcol, the office', 'contact, address, office, location, where, visit, meet, meeting, appointment, email, phone, number', 'Eshcol Global Services Private Limited
#714A, Cabin # 3, Spencer Plaza, 7th Floor, Phase-II, #769, Anna Salai, Thousand Lights, Chennai - 600 002, Tamil Nadu, India
📞 +91 81228 12340 · ✉️ support@eshcolglobal.com
We''re open Monday to Saturday, 9:00 am to 6:00 pm. Meetings by appointment: reply TEAM to fix a time.
https://www.eshcolglobal.com/contact-us/', 'answer', 130);
;;

CREATE TABLE stranger_answers (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  inbox_id      INT UNSIGNED NOT NULL,
  from_number   VARCHAR(15) NOT NULL,
  sender        ENUM('job_seeker','company','supplier','other','ack') NOT NULL,
  outcome       ENUM('answered','no_reply','for_you','failed') NOT NULL,
  their_text    VARCHAR(1500) NULL,
  reply         TEXT NULL,
  why           VARCHAR(300) NULL,
  facts_used    VARCHAR(600) NULL,
  stopped_by    VARCHAR(60) NULL,
  kb_used       VARCHAR(120) NULL,
  enquiry       VARCHAR(500) NULL,
  emailed_at    DATETIME NULL,
  followed_up_at DATETIME NULL,
  rating        TINYINT NULL,
  rated_at      DATETIME NULL,
  cost_usd      DECIMAL(8,5) NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_sa_inbox (inbox_id),
  KEY ix_sa_number (from_number, created_at),
  KEY ix_sa_sender (sender, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
;;

INSERT IGNORE INTO settings (k, v) VALUES ('stranger_answers', '1');
