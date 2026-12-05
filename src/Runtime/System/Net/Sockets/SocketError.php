<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Net\Sockets;

/**
 * System.Net.Sockets.SocketError: why the network failed, with .NET's (Windows') numbers: SocketException.SocketErrorCode.
 */
enum SocketError: int
{
    case Success = 0;
    case OperationAborted = 995;
    case IOPending = 997;
    case Interrupted = 10004;
    case AccessDenied = 10013;
    case Fault = 10014;
    case InvalidArgument = 10022;
    case TooManyOpenSockets = 10024;
    case WouldBlock = 10035;
    case InProgress = 10036;
    case AlreadyInProgress = 10037;
    case NotSocket = 10038;
    case DestinationAddressRequired = 10039;
    case MessageSize = 10040;
    case ProtocolType = 10041;
    case ProtocolOption = 10042;
    case ProtocolNotSupported = 10043;
    case SocketNotSupported = 10044;
    case OperationNotSupported = 10045;
    case ProtocolFamilyNotSupported = 10046;
    case AddressFamilyNotSupported = 10047;
    case AddressAlreadyInUse = 10048;
    case AddressNotAvailable = 10049;
    case NetworkDown = 10050;
    case NetworkUnreachable = 10051;
    case NetworkReset = 10052;
    case ConnectionAborted = 10053;
    case ConnectionReset = 10054;
    case NoBufferSpaceAvailable = 10055;
    case IsConnected = 10056;
    case NotConnected = 10057;
    case Shutdown = 10058;
    case TimedOut = 10060;
    case ConnectionRefused = 10061;
    case HostDown = 10064;
    case HostUnreachable = 10065;
    case ProcessLimit = 10067;
    case SystemNotReady = 10091;
    case VersionNotSupported = 10092;
    case NotInitialized = 10093;
    case Disconnecting = 10101;
    case TypeNotFound = 10109;
    case HostNotFound = 11001;
    case TryAgain = 11002;
    case NoRecovery = 11003;
    case NoData = 11004;
    case SocketError = -1;
}
