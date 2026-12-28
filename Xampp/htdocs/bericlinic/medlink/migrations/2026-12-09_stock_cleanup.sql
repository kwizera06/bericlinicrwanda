-- 2026-12-09: department / medicine clean-up (run once on the server database)
-- Each line matches both the id and the name, so it does nothing if a record is different on the server.

-- 1. Switch off the unused "Other" department
UPDATE departments SET is_active = 0 WHERE id = 85 AND code = 'OTHER';

-- 2. Mark these as medicine, so they show in the doctors' and nurses' lists
UPDATE items SET is_medication = 1 WHERE (id, name) IN ((84, 'Povidone 10%'), (100, 'LIDOCAINE 2%'), (237, 'Mesoprostol'));

-- 3. Switch off duplicate medicine names that hold no stock (the stocked name of the same medicine stays)
UPDATE items SET is_active = 0 WHERE (id, name) IN (
    (10471, 'ADRENALINE INJ. 1MG/ML'),
    (10499, 'ARTESUNATE AMPOULE'),
    (35,    'Artesunate Inject'),
    (10496, 'BUSCOPAN, 20MG'),
    (10485, 'CEFTRIAXONE INJ.'),
    (10302, 'DEPO PROVERA'),
    (357,   'Diclofenac 75mg/3ml injection'),
    (10479, 'DICLOFENAC 75MG/ML INJ.'),
    (10073, 'EMITINO/ONDANSETRON INJ.'),
    (10480, 'HYDROCORTISONE 100MG'),
    (10484, 'METOCLOPRAMIDE 10MG/ML'),
    (10075, 'NORMAL SALINE'),
    (294,   'Paracetamol 1g/100ml infusion'),
    (10476, 'PARACETAMOL IV'),
    (10475, 'POVIDONE IODINE 10%'),
    (10483, 'RINGER LACTATE 500ML'),
    (10481, 'TRAMADOL INJ.'),
    (9769,  'TRAMADOL 100MG/ML INJECTION'),
    (10494, 'WATER FOR INJECTION 10ML')
);
