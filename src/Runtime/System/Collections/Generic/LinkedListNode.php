<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Collections\Generic;

/**
 * System.Collections.Generic.LinkedListNode<T>: an element of a LinkedList<T>, which knows its neighbours.
 *
 * @template T
 */
final class LinkedListNode
{
    /**
     * The list the node is in; null when it is in none.
     *
     * @var LinkedList<T>|null
     */
    public ?LinkedList $List {
        get => $this->list;
    }

    /**
     * The next node; null for the last one.
     *
     * @var LinkedListNode<T>|null
     */
    public ?self $Next {
        get => $this->next;
    }

    /**
     * The previous node; null for the first one.
     *
     * @var LinkedListNode<T>|null
     */
    public ?self $Previous {
        get => $this->previous;
    }

    /**
     * @internal
     * @var LinkedList<T>|null
     */
    public ?LinkedList $list = null;

    /**
     * @internal
     * @var LinkedListNode<T>|null
     */
    public ?self $next = null;

    /**
     * @internal
     * @var LinkedListNode<T>|null
     */
    public ?self $previous = null;

    /** @param T $Value */
    public function __construct(
        /**
         * The element.
         *
         * @var T
         */
        public mixed $Value,
    ) {
    }
}
