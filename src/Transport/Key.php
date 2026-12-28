<?php

declare(strict_types=1);

namespace LibTmux\Transport;

/** A key that {@link \LibTmux\PaneTarget::sendKeys()} sends by name. */
enum Key: string
{
    case Enter = 'Enter';
    case Escape = 'Escape';
    case Tab = 'Tab';
    case Backspace = 'BSpace';
    case Space = 'Space';
    case Left = 'Left';
    case Right = 'Right';
    case Up = 'Up';
    case Down = 'Down';
    case CtrlC = 'C-c';
    case CtrlD = 'C-d';
}
