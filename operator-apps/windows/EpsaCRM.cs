using System;
using System.Diagnostics;
using System.IO;
using System.Windows.Forms;

class EpsaCRM {
    [STAThread] static void Main() {
        foreach (var folder in new[] {Environment.SpecialFolder.ProgramFilesX86, Environment.SpecialFolder.ProgramFiles, Environment.SpecialFolder.LocalApplicationData}) {
            var edge = Path.Combine(Environment.GetFolderPath(folder), @"Microsoft\Edge\Application\msedge.exe");
            if (!File.Exists(edge)) continue;
            Process.Start(edge, "--app=https://crm-whatsapp-epsa.vercel.app/admin/operator");
            return;
        }
        MessageBox.Show("Instala Microsoft Edge para abrir la bandeja de EPSA.", "EPSA CRM");
    }
}
