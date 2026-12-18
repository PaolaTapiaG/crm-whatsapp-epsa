package bo.epsa.operador;

import android.content.Context;
import android.content.SharedPreferences;
import com.getcapacitor.JSObject;
import com.getcapacitor.Plugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.annotation.CapacitorPlugin;

@CapacitorPlugin(name = "OperatorSession")
public class OperatorSessionPlugin extends Plugin {
    private SharedPreferences preferences() {
        return getContext().getSharedPreferences("epsa_operator_session", Context.MODE_PRIVATE);
    }

    @PluginMethod
    public void get(PluginCall call) {
        JSObject result = new JSObject();
        result.put("token", preferences().getString("token", null));
        call.resolve(result);
    }

    @PluginMethod
    public void set(PluginCall call) {
        String token = call.getString("token");
        if (token == null || token.isEmpty()) { call.reject("Missing token"); return; }
        preferences().edit().putString("token", token).apply();
        call.resolve();
    }

    @PluginMethod
    public void clear(PluginCall call) {
        preferences().edit().remove("token").apply();
        call.resolve();
    }
}
