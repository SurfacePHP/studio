$ErrorActionPreference = 'Stop'
# Windows PowerShell 5.1 lacks OpenFolderDialog. Use the Windows Common Item Dialog.
Add-Type -TypeDefinition @'
using System;
using System.IO;
using System.Runtime.InteropServices;

public static class StudioFolder {
    [ComImport, Guid("42F85136-DB7E-439C-85F1-E4075D135FC8"), InterfaceType(ComInterfaceType.InterfaceIsIUnknown)]
    interface IFileDialog {
        // COM slots must follow the order in shobjidl_core.h, including unused methods.
        [PreserveSig] int Show(IntPtr owner);
        void SetFileTypes();
        void SetFileTypeIndex();
        void GetFileTypeIndex();
        void Advise();
        void Unadvise();
        void SetOptions(uint options);
        void GetOptions(out uint options);
        void SetDefaultFolder();
        void SetFolder(IShellItem folder);
        void GetFolder();
        void GetCurrentSelection();
        void SetFileName();
        void GetFileName();
        void SetTitle([MarshalAs(UnmanagedType.LPWStr)] string title);
        void SetOkButtonLabel();
        void SetFileNameLabel();
        void GetResult(out IShellItem result);
    }

    [ComImport, Guid("43826D1E-E718-42EE-BC55-A1E261C37BFE"), InterfaceType(ComInterfaceType.InterfaceIsIUnknown)]
    interface IShellItem {
        void BindToHandler();
        void GetParent();
        void GetDisplayName(uint format, [MarshalAs(UnmanagedType.LPWStr)] out string name);
    }

    [DllImport("shell32.dll", CharSet = CharSet.Unicode, ExactSpelling = true)]
    static extern int SHCreateItemFromParsingName(string path, IntPtr context, ref Guid iid, out IShellItem item);

    public static string Choose(string start) {
        var clsid = new Guid("DC1C5A9C-E88A-4DDE-A5A1-60F82A20AEF7");
        var dialog = (IFileDialog)Activator.CreateInstance(Type.GetTypeFromCLSID(clsid));
        uint options;
        dialog.GetOptions(out options);
        dialog.SetOptions(options | 0x20u | 0x40u | 0x800u); // Pick folders, filesystem only, existing paths.
        dialog.SetTitle("Choose a folder - Surface Studio");
        IShellItem item;
        Guid iid = typeof(IShellItem).GUID;
        if (Directory.Exists(start) && SHCreateItemFromParsingName(start, IntPtr.Zero, ref iid, out item) == 0)
            dialog.SetFolder(item);
        int result = dialog.Show(IntPtr.Zero);
        if (result == unchecked((int)0x800704C7)) return ""; // User cancelled.
        Marshal.ThrowExceptionForHR(result);
        dialog.GetResult(out item);
        string path;
        item.GetDisplayName(0x80058000u, out path); // SIGDN_FILESYSPATH
        return path;
    }
}
'@
[Console]::OutputEncoding = [Text.UTF8Encoding]::new($false)
[Console]::Write([StudioFolder]::Choose($env:SURFACE_STUDIO_PROJECTS))
