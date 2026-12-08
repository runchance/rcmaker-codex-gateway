/* Build the bundled Windows launcher with Zig 0.15.2 from this directory:
 * zig cc -target x86_64-windows-gnu -municode "-Wl,--subsystem,windows" -Os -s -o windows-background-x64.exe windows-background.c -lshell32
 */
#define _WIN32_WINNT 0x0a00
#include <windows.h>
#include <shellapi.h>
#include <stdio.h>
#include <stdlib.h>
#include <wchar.h>

static int failed(const char *operation)
{
    DWORD error = GetLastError();
    fprintf(stderr, "[windows-background] %s failed (%lu).\n", operation, (unsigned long)error);
    return 125;
}

/* Only the first argument is consumed here. It is a file path or a dash.
 * Leave the child's original command line intact, including its quoting.
 */
static const wchar_t *child_arguments(const wchar_t *arguments)
{
    if (*arguments == L'"') {
        const wchar_t *end = wcschr(arguments + 1, L'"');
        arguments = end ? end + 1 : arguments;
    } else {
        arguments += wcscspn(arguments, L" \t");
    }
    return arguments + wcsspn(arguments, L" \t");
}

static BOOL publish_pid(const wchar_t *path, DWORD pid)
{
    if (wcscmp(path, L"-") == 0) return TRUE;
    HANDLE file = CreateFileW(path, GENERIC_WRITE, FILE_SHARE_READ, NULL, CREATE_NEW,
        FILE_ATTRIBUTE_TEMPORARY, NULL);
    if (file == INVALID_HANDLE_VALUE) return FALSE;
    DWORD written = 0;
    BOOL success = WriteFile(file, &pid, sizeof(pid), &written, NULL);
    DWORD error = success ? ERROR_WRITE_FAULT : GetLastError();
    CloseHandle(file);
    if (success && written == sizeof(pid)) return TRUE;
    SetLastError(error);
    return FALSE;
}

int WINAPI wWinMain(HINSTANCE instance, HINSTANCE previous, PWSTR arguments, int show)
{
    (void)instance;
    (void)previous;
    (void)show;

    int count = 0;
    LPWSTR *argv = CommandLineToArgvW(GetCommandLineW(), &count);
    if (!argv || count < 3) return 125;
    wchar_t *command = _wcsdup(child_arguments(arguments));
    if (!command) return 125;

    STARTUPINFOEXW startup = {0};
    startup.StartupInfo.cb = sizeof(startup);
    startup.StartupInfo.dwFlags = STARTF_USESTDHANDLES;
    startup.StartupInfo.hStdInput = GetStdHandle(STD_INPUT_HANDLE);
    startup.StartupInfo.hStdOutput = GetStdHandle(STD_OUTPUT_HANDLE);
    startup.StartupInfo.hStdError = GetStdHandle(STD_ERROR_HANDLE);
    HANDLE streams[] = {startup.StartupInfo.hStdInput, startup.StartupInfo.hStdOutput,
        startup.StartupInfo.hStdError};
    HANDLE handles[3];
    SIZE_T used = 0;
    for (SIZE_T i = 0; i < ARRAYSIZE(streams); ++i) {
        if (!streams[i] || streams[i] == INVALID_HANDLE_VALUE) return 125;
        SIZE_T j = 0;
        while (j < used && handles[j] != streams[i]) ++j;
        if (j == used) handles[used++] = streams[i];
    }

    HANDLE job = CreateJobObjectW(NULL, NULL);
    if (!job) return failed("CreateJobObjectW");
    JOBOBJECT_EXTENDED_LIMIT_INFORMATION limits = {0};
    limits.BasicLimitInformation.LimitFlags = JOB_OBJECT_LIMIT_KILL_ON_JOB_CLOSE;
    if (!SetInformationJobObject(job, JobObjectExtendedLimitInformation, &limits, sizeof(limits))) {
        return failed("SetInformationJobObject");
    }

    SIZE_T bytes = 0;
    InitializeProcThreadAttributeList(NULL, 2, 0, &bytes);
    startup.lpAttributeList = HeapAlloc(GetProcessHeap(), 0, bytes);
    if (!startup.lpAttributeList) return 125;
    if (!InitializeProcThreadAttributeList(startup.lpAttributeList, 2, 0, &bytes)) {
        return failed("InitializeProcThreadAttributeList");
    }
    if (!UpdateProcThreadAttribute(startup.lpAttributeList, 0, PROC_THREAD_ATTRIBUTE_HANDLE_LIST,
            handles, used * sizeof(HANDLE), NULL, NULL)) {
        return failed("UpdateProcThreadAttribute(handles)");
    }
    // Assign at process creation so a launcher exit cannot leave an unowned child.
    if (!UpdateProcThreadAttribute(startup.lpAttributeList, 0, PROC_THREAD_ATTRIBUTE_JOB_LIST,
            &job, sizeof(job), NULL, NULL)) {
        return failed("UpdateProcThreadAttribute(job)");
    }

    PROCESS_INFORMATION child = {0};
    if (!CreateProcessW(argv[2], command, NULL, NULL, TRUE,
            CREATE_NO_WINDOW | EXTENDED_STARTUPINFO_PRESENT, NULL, NULL, &startup.StartupInfo, &child)) {
        return failed("CreateProcessW");
    }
    if (!publish_pid(argv[1], child.dwProcessId)) return failed("Publish child PID");

    DWORD exit_code = 0;
    if (WaitForSingleObject(child.hProcess, INFINITE) != WAIT_OBJECT_0
            || !GetExitCodeProcess(child.hProcess, &exit_code)) {
        return failed("Wait for child");
    }
    CloseHandle(child.hThread);
    CloseHandle(child.hProcess);
    CloseHandle(job);
    DeleteProcThreadAttributeList(startup.lpAttributeList);
    HeapFree(GetProcessHeap(), 0, startup.lpAttributeList);
    LocalFree(argv);
    free(command);
    return (int)exit_code;
}
