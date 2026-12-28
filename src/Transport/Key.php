<?php

declare(strict_types=1);

namespace LibTmux\Transport;

/** A key that {@link \LibTmux\PaneTarget::sendKeys()} sends by name. */
enum Key: string
{
    /** The Enter key. */
    case Enter = 'Enter';
    /** The Escape key. */
    case Escape = 'Escape';
    /** The Tab key. */
    case Tab = 'Tab';
    /** The Backspace key, which tmux calls `BSpace`. */
    case Backspace = 'BSpace';
    /** The space bar. */
    case Space = 'Space';
    /** The left arrow key. */
    case Left = 'Left';
    /** The right arrow key. */
    case Right = 'Right';
    /** The up arrow key. */
    case Up = 'Up';
    /** The down arrow key. */
    case Down = 'Down';
    /** Ctrl+C, which a terminal normally turns into an interrupt. */
    case CtrlC = 'C-c';
    /** Ctrl+D, which a terminal normally reads as the end of the input. */
    case CtrlD = 'C-d';
}
