-- Sample manual SQL INSERT for Secret Santa events
-- Plaintext admin password for this sample event: santa123
-- (Pre-hashed with PHP password_hash('santa123', PASSWORD_BCRYPT))

INSERT INTO events (label, password, icon_file_url, bkg_file_url, locked, closed, description)
VALUES (
    'Holiday Secret Santa 2026',
    '$2y$12$1a.sK5KQ9BIOdif09sLtNu7PyCgUXU3CDAiHXvIysckwmCjb/T1TO',
    '',
    '',
    0,
    0,
    'Welcome to our annual Secret Santa gift exchange! Join below and add a few gift ideas to your wishlist.'
);
