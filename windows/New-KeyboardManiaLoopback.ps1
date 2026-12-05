$ErrorActionPreference = 'Stop'
if (-not ('KeyboardManiaLoopback' -as [type])) {
Add-Type -TypeDefinition @"
using System;
using System.Runtime.InteropServices;
[ComImport, Guid("EA264200-3328-49E5-8815-73649A8748BE"), InterfaceType(ComInterfaceType.InterfaceIsIUnknown)]
interface IMidiTransport {
    void Activate(ref Guid iid, [MarshalAs(UnmanagedType.Interface)] out IMidiConfig manager);
}
[ComImport, Guid("f19dd642-1809-4497-9eee-f230b11bd6fb"), InterfaceType(ComInterfaceType.InterfaceIsIUnknown)]
interface IMidiConfig {
    void Initialize(Guid transport, IntPtr devices, IntPtr service);
    void UpdateConfiguration([MarshalAs(UnmanagedType.LPWStr)] string json, [MarshalAs(UnmanagedType.LPWStr)] out string response);
    void Shutdown();
}
public static class KeyboardManiaLoopback {
    public static string Configure(string json) {
        Guid id = new Guid("2BA15E4E-5417-4A66-85B8-2B2260EFBC84");
        var transport = (IMidiTransport)Activator.CreateInstance(Type.GetTypeFromCLSID(id, true));
        var iid = typeof(IMidiConfig).GUID;
        IMidiConfig config;
        transport.Activate(ref iid, out config);
        config.Initialize(id, IntPtr.Zero, IntPtr.Zero);
        try {string response; config.UpdateConfiguration(json, out response); return response;}
        finally {config.Shutdown();}
    }
}
"@
}
$transport = '{942BF02D-93C0-4EA8-B03E-D51156CA75E1}'
$pair = '{2DA3D302-7D44-4DF0-9274-C71E1972FEBA}'
$config = @{endpointTransportPluginSettings=@{$transport=@{create=@{$pair=@{
    endpointA=@{name='KeyboardMania Send'; description='KeyboardMania controller output'; uniqueIdentifier='KBMANIASEND'}
    endpointB=@{name='KeyboardMania DAW'; description='DAW instrument input'; uniqueIdentifier='KBMANIADAW'}
}}}}}
$response = [KeyboardManiaLoopback]::Configure(($config | ConvertTo-Json -Depth 9 -Compress))
if (!(($response | ConvertFrom-Json).success)) { throw "Loopback creation failed: $response" }
