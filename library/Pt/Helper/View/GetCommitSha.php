<?php

class Pt_Helper_View_GetCommitSha extends Zend_View_Helper_Abstract
{
    /**
     * The commit this install is running, or null if it is unknown. Returns
     * the short form (7 characters) for the footer unless $short is false.
     * Pt_Commons_CommitSha does the lookup.
     */
    public function getCommitSha(bool $short = true): ?string
    {
        return $short ? Pt_Commons_CommitSha::short() : Pt_Commons_CommitSha::current();
    }
}
