-- Run once in each school database. Re-running preserves existing switches.
INSERT INTO whatsapp_message_configuration (slug, is_enabled)
SELECT events.slug, 'N'
FROM (
    SELECT 'admission_interview' AS slug
    UNION ALL SELECT 'admission_verified'
    UNION ALL SELECT 'admission_approved'
) AS events
WHERE NOT EXISTS (
    SELECT 1 FROM whatsapp_message_configuration AS config
    WHERE config.slug = events.slug
);

-- Change N to Y for the events you want, then run the relevant line.
-- UPDATE whatsapp_message_configuration SET is_enabled = 'Y' WHERE slug = 'admission_interview';
-- UPDATE whatsapp_message_configuration SET is_enabled = 'Y' WHERE slug = 'admission_verified';
-- UPDATE whatsapp_message_configuration SET is_enabled = 'Y' WHERE slug = 'admission_approved';

SELECT slug, is_enabled FROM whatsapp_message_configuration
WHERE slug IN ('admission_interview', 'admission_verified', 'admission_approved');
