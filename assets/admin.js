jQuery(function ($) {
  const $status = $("#replicawp_status");
  const $progress = $("#replicawp_progress");
  const $bar = $(".replicawp-progressbar-inner");
  const $log = $("#replicawp_log");
  const $result = $("#replicawp_result");

  const $runWrap = $("#replicawp_run_wrap");
  const $runCmd = $("#replicawp_run_command");
  const $copyRunBtn = $("#replicawp_copy_run");
  const $copyRunStatus = $("#replicawp_copy_run_status");

  $copyRunBtn.on("click", async function () {
    const text = $runCmd.val();
    if (!text) return;

    try {
      if (navigator.clipboard && window.isSecureContext) {
        await navigator.clipboard.writeText(text);
      } else {
        $runCmd[0].select();
        document.execCommand("copy");
        $runCmd[0].setSelectionRange(0, 0);
      }
      $copyRunStatus.text("Copied!");
      setTimeout(() => $copyRunStatus.text(""), 1200);
    } catch (e) {
      $copyRunStatus.text("Copy failed");
    }
  });

  function post(action, data) {
    return $.post(
      ReplicaWP.ajaxUrl,
      Object.assign(
        {
          action,
          nonce: ReplicaWP.nonce,
        },
        data || {}
      )
    );
  }

  async function poll(jobId) {
    while (true) {
      const res = await post("replicawp_run_step", { job_id: jobId });
      if (!res.success) throw new Error(res.data?.message || "Failed");

      const d = res.data;
      $progress.show();
      $bar.css("width", `${d.progress_percent}%`);
      $log.text((d.log_lines || []).join("\n"));

      if (d.status === "done") {
        $status.text("Done.");
        $result
          .show()
          .html(
            `<p><a class="button" href="${d.download_url}">Download ZIP</a> <code>${d.filename}</code></p>`
          );
        $runWrap.show();
        break;
      }

      if (d.status === "failed") {
        $status.text("Failed.");
        $result
          .show()
          .html(`<p><strong>Error:</strong> ${d.error || "Unknown error"}</p>`);
        break;
      }

      $status.text(`${d.step_label}…`);
      await new Promise((r) => setTimeout(r, 600));
    }
  }

  function getPreset() {
    return $('input[name="replicawp_preset"]:checked').val() || "custom";
  }

  function applyPreset(preset) {
    if (preset === "beginner") {
      $("#replicawp_export_wpcontent").prop("checked", true);
      $("#replicawp_export_db").prop("checked", true);
      $("#replicawp_scrub_emails").prop("checked", true);
    } else if (preset === "developer") {
      $("#replicawp_export_wpcontent").prop("checked", true);
      $("#replicawp_export_db").prop("checked", true);
      $("#replicawp_scrub_emails").prop("checked", false);
    }
  }

  $('input[name="replicawp_preset"]').on("change", function () {
    applyPreset(getPreset());
  });

  applyPreset(getPreset());

  $("#replicawp_start").on("click", async function () {
    $runWrap.hide();
    $copyRunStatus.text("");

    $status.text("Starting…");
    $result.hide().empty();
    $progress.hide();
    $bar.css("width", "0%");
    $log.text("");

    try {
      const opts = {
        export_wpcontent: $("#replicawp_export_wpcontent").is(":checked")
          ? 1
          : 0,
        export_db: $("#replicawp_export_db").is(":checked") ? 1 : 0,
        scrub_emails: $("#replicawp_scrub_emails").is(":checked") ? 1 : 0,
        local_port: $("#replicawp_local_port").val() || "8080",
        wpcontent_mode:
          $('input[name="replicawp_wpcontent_mode"]:checked').val() || "active",
      };

      const start = await post("replicawp_start_job", opts);
      if (!start.success)
        throw new Error(start.data?.message || "Failed to start job");
      await poll(start.data.job_id);
    } catch (e) {
      $status.text("Error.");
      $result.show().html(`<p><strong>${e.message}</strong></p>`);
    }
  });

  function humanBytes(bytes) {
    bytes = parseInt(bytes || 0, 10);
    const units = ["B", "KB", "MB", "GB", "TB"];
    let i = 0;
    while (bytes >= 1024 && i < units.length - 1) {
      bytes /= 1024;
      i++;
    }
    return `${bytes.toFixed(i === 0 ? 0 : 1)} ${units[i]}`;
  }

  function renderOverview(data) {
    const site = data.site || {};
    const php = data.php || {};
    const db = data.db || {};
    const ini = php.ini || {};

    const html = `
WP: ${site.wp_version || "—"} | Multisite: ${site.multisite ? "yes" : "no"}<br/>
Theme: ${site.theme_name || site.theme_stylesheet || "—"} (${
      site.theme_version || "—"
    })<br/>
PHP: ${php.version || "—"} | memory_limit: ${
      ini.memory_limit || "—"
    } | max_execution_time: ${ini.max_execution_time || "—"}<br/>
Upload: ${ini.upload_max_filesize || "—"} | post_max_size: ${
      ini.post_max_size || "—"
    }<br/>
DB: ${db.name || "—"} | tables: ${db.tables ?? "—"} | size: ${humanBytes(
      db.size_bytes
    )} | prefix: ${db.prefix || "—"}<br/>
Home: ${site.home || "—"}
  `.trim();

    $("#replicawp_overview").html(html);
  }

  function toggleWpContentMode() {
    $("#replicawp_wpcontent_mode").toggle(
      $("#replicawp_export_wpcontent").is(":checked")
    );
  }

  $("#replicawp_export_wpcontent").on("change", toggleWpContentMode);
  toggleWpContentMode();

  function loadOverview() {
    post("replicawp_site_overview")
      .done((res) => {
        if (res && res.success) renderOverview(res.data);
        else
          $("#replicawp_overview").text(
            res?.data?.message || "Failed to load overview."
          );
      })
      .fail((xhr) =>
        $("#replicawp_overview").text(
          `Failed to load overview (${xhr.status}).`
        )
      );
  }

  $(function () {
    loadOverview();
  });
});
