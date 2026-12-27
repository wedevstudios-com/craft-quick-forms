<?php

namespace wedevstudios\quickforms\web;

/**
 * Who may use one controller action, and how it's asked for.
 *
 * Every action of the plugin names one of these in its controller's `access()` list, and
 * {@see \wedevstudios\quickforms\controllers\BaseController} refuses any action that doesn't. There's no
 * default: an action someone forgot to list can't be reached.
 */
final class Access
{
    /**
     * @param string[] $permissions All of these, each with the permissions it's nested under
     * @param bool $visitors Whether visitors who aren't signed in may use it (front-end actions)
     * @param bool $post Whether it only answers POST requests, because it changes something
     * @param bool $cp Whether it only answers control panel requests
     * @param string $reason Why visitors may use it; required for every public action
     * @param bool $admin Whether only admins may use it, whatever permissions others hold
     */
    private function __construct(
        public readonly array $permissions,
        public readonly bool $visitors,
        public readonly bool $post,
        public readonly bool $cp,
        public readonly string $reason,
        public readonly bool $admin = false,
    ) {
    }

    /**
     * The same, for admins only: for actions that make what only admins may (forms, statuses and assets at once).
     */
    public function forAdmins(): self
    {
        return new self($this->permissions, false, $this->post, $this->cp, $this->reason, true);
    }

    /**
     * A control panel action that reads, for users who hold all the given permissions.
     */
    public static function view(string ...$permissions): self
    {
        return new self(array_values($permissions), false, false, true, '');
    }

    /**
     * A control panel action that changes something: POST only, for users who hold all the given permissions.
     */
    public static function change(string ...$permissions): self
    {
        return new self(array_values($permissions), false, true, true, '');
    }

    /**
     * A front-end action anybody may use, such as submitting a form. What it acts on is checked by the action
     * itself, with signed tokens: never with IDs taken from the request.
     */
    public static function visitors(string $reason, bool $post = true): self
    {
        return new self([], true, $post, false, $reason);
    }

    /**
     * An action for signed-in users whose access depends on the object it's about (a submission's own edit link,
     * a download of a file of a submission they may view). The action checks the object; the base controller only
     * requires a signed-in user.
     */
    public static function signedIn(string $reason, bool $post = false): self
    {
        return new self([], false, $post, false, $reason);
    }
}
