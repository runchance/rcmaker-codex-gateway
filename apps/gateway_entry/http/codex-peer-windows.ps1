$ErrorActionPreference = 'Stop'
Add-Type -TypeDefinition @'
using System;
using System.IO;
using System.Runtime.InteropServices;
using System.Security.Principal;
using System.Text;
using System.Text.RegularExpressions;

// Resolve only the two ends of an established IPv4 loopback connection. The
// caller cannot supply a PID, remote address or an environment variable name.
public static class CodexLoopbackPeer
{
    [DllImport("iphlpapi.dll")]
    private static extern uint GetExtendedTcpTable(IntPtr table, ref int size, bool sort, int family, int kind, uint reserved);
    [DllImport("kernel32.dll")]
    private static extern IntPtr OpenProcess(uint access, bool inherit, int processId);
    [DllImport("kernel32.dll")]
    private static extern bool CloseHandle(IntPtr handle);
    [DllImport("kernel32.dll", CharSet = CharSet.Unicode)]
    private static extern bool QueryFullProcessImageName(IntPtr process, int flags, StringBuilder name, ref int size);
    [DllImport("kernel32.dll")]
    private static extern bool IsWow64Process(IntPtr process, out bool wow64);
    [DllImport("advapi32.dll")]
    private static extern bool OpenProcessToken(IntPtr process, uint access, out IntPtr token);
    [DllImport("kernel32.dll")]
    private static extern bool ReadProcessMemory(IntPtr process, IntPtr address, byte[] buffer, UIntPtr size, out UIntPtr read);
    [DllImport("ntdll.dll")]
    private static extern int NtQueryInformationProcess(IntPtr process, int type, IntPtr buffer, int size, out int returned);

    private static int Port(IntPtr table, int offset)
    {
        return Marshal.ReadByte(table, offset) * 256 + Marshal.ReadByte(table, offset + 1);
    }

    private static int Owner(int clientPort, int serverPort)
    {
        int size = 0;
        GetExtendedTcpTable(IntPtr.Zero, ref size, false, 2, 5, 0);
        // AF_INET, TCP_TABLE_OWNER_PID_ALL, MIB_TCPROW_OWNER_PID.
        for (int attempt = 0; attempt < 3 && size > 4 && size <= 8388608; attempt++) {
            int capacity = size;
            IntPtr table = Marshal.AllocHGlobal(capacity);
            try {
                uint status = GetExtendedTcpTable(table, ref size, false, 2, 5, 0);
                if (status == 122) continue;
                if (status != 0) return 0;
                int count = Marshal.ReadInt32(table), owner = 0;
                if (count < 0 || count > (capacity - 4) / 24) return 0;
                for (int row = 4; row < 4 + count * 24; row += 24) {
                    if (Marshal.ReadInt32(table, row) != 5 || Marshal.ReadInt32(table, row + 4) != 0x0100007f
                        || Marshal.ReadInt32(table, row + 12) != 0x0100007f || Port(table, row + 8) != clientPort
                        || Port(table, row + 16) != serverPort) continue;
                    if (owner != 0) return 0;
                    owner = Marshal.ReadInt32(table, row + 20);
                }
                return owner;
            } finally { Marshal.FreeHGlobal(table); }
        }
        return 0;
    }

    private static IntPtr Pointer(IntPtr process, IntPtr address)
    {
        byte[] bytes = new byte[8];
        UIntPtr read;
        if (!ReadProcessMemory(process, address, bytes, (UIntPtr)8, out read) || read.ToUInt64() != 8) return IntPtr.Zero;
        return (IntPtr)BitConverter.ToInt64(bytes, 0);
    }

    private static bool SameUser(IntPtr process)
    {
        IntPtr token;
        if (!OpenProcessToken(process, 8, out token)) return false; // TOKEN_QUERY.
        try {
            using (WindowsIdentity peer = new WindowsIdentity(token))
            using (WindowsIdentity gateway = WindowsIdentity.GetCurrent())
                return peer.User != null && peer.User.Equals(gateway.User);
        } finally { CloseHandle(token); }
    }

    public static string LaunchThread(int clientPort, int serverPort)
    {
        // The Windows gateway and Codex are shipped as x64. Never interpret a WOW64 PEB.
        if (IntPtr.Size != 8 || clientPort < 1 || clientPort > 65535 || serverPort < 1 || serverPort > 65535) return "";
        int pid = Owner(clientPort, serverPort);
        if (pid < 1) return "";
        IntPtr process = OpenProcess(0x1010, false, pid); // Query limited information and read only.
        if (process == IntPtr.Zero) return "";
        try {
            int nameSize = 1024;
            StringBuilder name = new StringBuilder(nameSize);
            bool wow64;
            if (!QueryFullProcessImageName(process, 0, name, ref nameSize)
                || !String.Equals(Path.GetFileName(name.ToString()), "codex.exe", StringComparison.OrdinalIgnoreCase)
                || !IsWow64Process(process, out wow64) || wow64 || !SameUser(process)) return "";
            IntPtr info = Marshal.AllocHGlobal(48);
            IntPtr parameters;
            try {
                int returned;
                if (NtQueryInformationProcess(process, 0, info, 48, out returned) != 0) return "";
                IntPtr peb = Marshal.ReadIntPtr(info, 8);
                if (peb == IntPtr.Zero) return "";
                parameters = Pointer(process, IntPtr.Add(peb, 0x20)); // PEB.ProcessParameters.
            } finally { Marshal.FreeHGlobal(info); }
            if (parameters == IntPtr.Zero) return "";
            IntPtr address = Pointer(process, IntPtr.Add(parameters, 0x80)); // RTL_USER_PROCESS_PARAMETERS.Environment.
            if (address == IntPtr.Zero) return "";
            return ReadLaunchThread(process, address, clientPort, serverPort, pid);
        } finally { CloseHandle(process); }
    }

    private static string ReadLaunchThread(IntPtr process, IntPtr address, int clientPort, int serverPort, int pid)
    {
        // Parse the bounded UTF-16 environment in page-sized slices. Output can be
        // only a UUID, and arbitrary variable values never leave this process.
        var entry = new StringBuilder(160);
        string thread = "";
        bool toolCall = false, tooLong = false;
        for (int offset = 0; offset < 131072;) {
            int size = Math.Min(131072 - offset, 4096 - (int)((address.ToInt64() + offset) & 4095));
            byte[] bytes = new byte[size];
            UIntPtr read;
            if (!ReadProcessMemory(process, IntPtr.Add(address, offset), bytes, (UIntPtr)size, out read)
                || read.ToUInt64() != (ulong)size) break;
            for (int i = 0; i < size; i += 2) {
                char character = (char)(bytes[i] | (bytes[i + 1] << 8));
                if (character == 0) {
                    if (entry.Length == 0 && !tooLong)
                        return toolCall && thread.Length != 0 && Owner(clientPort, serverPort) == pid ? thread : "";
                    if (!tooLong) {
                        string value = entry.ToString();
                        if (value.StartsWith("CODEX_THREAD_ID=", StringComparison.OrdinalIgnoreCase)) {
                            string id = value.Substring(16);
                            if (Regex.IsMatch(id, @"\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z",
                                RegexOptions.IgnoreCase | RegexOptions.CultureInvariant)) thread = id.ToLowerInvariant();
                        } else if (value.StartsWith("CODEX_TOOL_CALL_ID=", StringComparison.OrdinalIgnoreCase)) {
                            toolCall = value.Length > 19;
                        }
                    }
                    entry.Clear();
                    tooLong = false;
                } else if (entry.Length < 160) entry.Append(character);
                else tooLong = true;
            }
            offset += size;
        }
        return "";
    }
}
'@
