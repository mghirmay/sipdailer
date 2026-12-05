<?php

function test_passwords_from_plaintext()
{
    $h = SinitPasswords::fromMagnus('plainpw1');
    assert_true(strpos($h, '$') === 0, 'hashed');
    assert_true(SinitPasswords::verify('plainpw1', $h));
    assert_true(!SinitPasswords::verify('plainpw2', $h));
    assert_true(!SinitPasswords::needsRehash($h));
    assert_true(SinitPasswords::verifyMagnusUnchanged($h, 'plainpw1'));
    assert_true(!SinitPasswords::verifyMagnusUnchanged($h, 'changed'));
}

function test_passwords_from_md5()
{
    $h = SinitPasswords::fromMagnus('5F4DCC3B5AA765D61D8327DEB882CF99'); // md5("password")
    assert_eq('md5:5f4dcc3b5aa765d61d8327deb882cf99', $h);
    assert_true(SinitPasswords::verify('password', $h));
    assert_true(SinitPasswords::verify('5f4dcc3b5aa765d61d8327deb882cf99', $h), 'could also be a plain 32-hex password');
    assert_true(!SinitPasswords::verify('Password', $h));
    assert_true(SinitPasswords::needsRehash($h));
    assert_true(SinitPasswords::verifyMagnusUnchanged($h, '5f4dcc3b5aa765d61d8327deb882cf99'));
}

function test_passwords_from_sha1_like_magnusbilling_admin()
{
    $h = SinitPasswords::fromMagnus('74913F5CD5F61EC0BCFDB775414C2FB3D161B620'); // sha1("adminpass")
    assert_eq('sha1:74913f5cd5f61ec0bcfdb775414c2fb3d161b620', $h);
    assert_true(SinitPasswords::verify('adminpass', $h));
    assert_true(!SinitPasswords::verify('adminpas', $h));
    assert_true(SinitPasswords::needsRehash($h));
    assert_true(SinitPasswords::verifyMagnusUnchanged($h, '74913f5cd5f61ec0bcfdb775414c2fb3d161b620'));
}

function test_passwords_empty_never_match()
{
    assert_eq('', SinitPasswords::fromMagnus(''));
    assert_true(!SinitPasswords::verify('', ''));
    assert_true(!SinitPasswords::verify('x', ''));
    assert_true(!SinitPasswords::verify('', 'md5:d41d8cd98f00b204e9800998ecf8427e'), 'md5 of empty string');
}
