package bo.epsa.operador;

import android.app.Activity;
import android.app.AlertDialog;
import android.content.ActivityNotFoundException;
import android.content.Intent;
import android.net.Uri;
import android.os.Bundle;

public class Inbox extends Activity {
    public void onCreate(Bundle state) {
        super.onCreate(state);
        Intent inbox = new Intent(Intent.ACTION_VIEW, Uri.parse("https://crm-whatsapp-epsa-gg4e8uo14-andymndz2704-gmailcoms-projects.vercel.app/admin/operator"));
        inbox.setPackage("com.android.chrome");
        try {
            startActivity(inbox);
            finish();
        } catch (ActivityNotFoundException e) {
            new AlertDialog.Builder(this).setMessage("Instala o habilita Chrome para recibir los avisos del CRM.")
                .setPositiveButton("Cerrar", (dialog, which) -> finish()).show();
        }
    }
}
