<?php

namespace App\Models;

class AuthorizationCode
{

    public $id;
    public $code_verifier;
    public $organization_slug;
    public $redirect_uri;
    /** Stream à autoriser une fois l'association connectée, null pour un simple renouvellement de token. */
    public $charity_stream_guid;
    public $creation_date;
    public $last_update;
}
