-- Apply after publishing the application that writes _columnOrderVersion=1.
-- Reapplying removes only legacy preferences and preserves new customizations.
DELETE p
FROM user_view_preferences p
JOIN table_definitions t ON t.id = p.table_id
WHERE t.slug IN ('international', 'international-requests')
  AND COALESCE(JSON_VALUE(p.settings, '$._columnOrderVersion' RETURNING UNSIGNED), 0) < 1;
