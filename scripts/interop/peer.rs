use libtmux_core::{
    ServerIdentity, TmuxVersion,
    formats::{FormatPlan, ListProfile},
    query::{FilterExpr, Filterable},
    snapshot::{
        ClientInfo, PaneInfo, SessionInfo, WindowInfo, hydrate_client_infos_from_stdout,
        hydrate_pane_projections_from_stdout, hydrate_session_infos_from_stdout,
        hydrate_window_projections_from_stdout, pane_projection_plan, window_projection_plan,
    },
};
use serde_json::{Map, Value, json};
use std::{
    env,
    error::Error,
    fs,
    io::{self, Read},
    path::Path,
};

fn check<T: Filterable>(
    cases: &Map<String, Value>,
    model: &str,
    rows: &[&T],
    results: &mut Map<String, Value>,
) -> Result<(), Box<dyn Error>> {
    for (label, case) in cases {
        if case["model"] != model {
            continue;
        }
        let response = match serde_json::from_value::<FilterExpr<T>>(case["document"].clone()) {
            Err(error) => json!({"refusal": error.to_string()}),
            Ok(filter) => {
                let matches: Vec<_> = rows.iter().map(|row| filter.matches(row)).collect();
                json!({"matches": matches, "document": serde_json::to_value(&filter)?})
            }
        };
        results.insert(label.clone(), response);
    }
    Ok(())
}

fn main() -> Result<(), Box<dyn Error>> {
    let args: Vec<_> = env::args().collect();
    let version = TmuxVersion::parse_output(b"tmux 3.8\n")?;
    let sessions = FormatPlan::for_profile(ListProfile::Sessions, &version);
    let windows = window_projection_plan(&version)?;
    let panes = pane_projection_plan(&version)?;
    let clients = FormatPlan::for_profile(ListProfile::Clients, &version);

    if args.get(1).map(String::as_str) == Some("templates") {
        println!(
            "{}",
            json!({
                "session": sessions.template(), "window": windows.template(),
                "pane": panes.template(), "client": clients.template(),
            })
        );
        return Ok(());
    }

    let [_, socket_path, directory] = args.as_slice() else {
        return Err("expected templates, or a socket path and native listing directory".into());
    };
    let identity = ServerIdentity::from_socket_path(socket_path.into());
    let directory = Path::new(directory);
    let mut input = Vec::new();
    io::stdin().read_to_end(&mut input)?;
    let cases: Map<String, Value> = serde_json::from_slice(&input)?;

    let session_rows =
        hydrate_session_infos_from_stdout(&sessions, &fs::read(directory.join("session"))?)?;
    let window_rows = hydrate_window_projections_from_stdout(
        &identity,
        &windows,
        &fs::read(directory.join("window"))?,
    )?;
    let pane_rows = hydrate_pane_projections_from_stdout(
        &identity,
        &panes,
        &fs::read(directory.join("pane"))?,
    )?;
    let client_rows =
        hydrate_client_infos_from_stdout(&clients, &fs::read(directory.join("client"))?)?;

    let mut results = Map::new();
    check::<SessionInfo>(
        &cases,
        "session",
        &session_rows.iter().collect::<Vec<_>>(),
        &mut results,
    )?;
    check::<WindowInfo>(
        &cases,
        "window",
        &window_rows
            .iter()
            .map(|row| row.window())
            .collect::<Vec<_>>(),
        &mut results,
    )?;
    check::<PaneInfo>(
        &cases,
        "pane",
        &pane_rows.iter().map(|row| row.pane()).collect::<Vec<_>>(),
        &mut results,
    )?;
    check::<ClientInfo>(
        &cases,
        "client",
        &client_rows.iter().collect::<Vec<_>>(),
        &mut results,
    )?;
    println!("{}", Value::Object(results));

    Ok(())
}
